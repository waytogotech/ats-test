<?php



namespace App\Jobs;



use App\Models\Candidates\Candidate;

use App\Models\Candidates\ResumeImportBatch;

use App\Models\Candidates\ResumeImportItem;

use App\Services\Candidates\CandidateBulkFieldRules;

use App\Services\ResumeParserService;

use Illuminate\Bus\Queueable;

use Illuminate\Contracts\Queue\ShouldQueue;

use Illuminate\Foundation\Bus\Dispatchable;

use Illuminate\Http\UploadedFile;

use Illuminate\Queue\InteractsWithQueue;

use Illuminate\Queue\SerializesModels;

use Illuminate\Support\Facades\DB;

use Illuminate\Support\Facades\Cache;

use Illuminate\Support\Facades\Log;

use Illuminate\Support\Facades\Storage;

use Throwable;



class ParseResumeImportItemJob implements ShouldQueue

{

    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;



    public int $tries = 1;

    public int $timeout = 300;



    public function __construct(public int $itemId)

    {

        $this->onQueue('resume-parse');

    }



    // public function handle(ResumeParserService $resumeParserService): void

    // {

    //     $item = ResumeImportItem::query()->find($this->itemId);



    //     if (! $item) {

    //         return;

    //     }



    //     if (

    //         in_array(

    //             $item->parse_status,

    //             [

    //                 'ready',

    //                 'existing',

    //                 'duplicate',

    //                 'saved',

    //                 'skipped',

    //             ],

    //             true

    //         )

    //     ) {

    //         $this->refreshBatch($item->batch_id);



    //         return;

    //     }



    //     try {

    //         $item->update([

    //             'parse_status' => 'processing',

    //             'error_message' => null,

    //         ]);



    //         $absolutePath = Storage::disk('public')->path(

    //             $item->stored_file_path

    //         );



    //         if (! is_file($absolutePath)) {

    //             throw new \RuntimeException(

    //                 'Stored resume file was not found.'

    //             );

    //         }



    //         $uploadedFile = new UploadedFile(

    //             $absolutePath,

    //             $item->original_file_name,

    //             mime_content_type($absolutePath) ?: null,

    //             null,

    //             true

    //         );



    //         /*

    //          * Existing parser integration remains unchanged. The parser extracts

    //          * and normalizes the data that is returned to the frontend for prefill.

    //          */

    //         $parsed = $resumeParserService->parse($uploadedFile);



    //         if (

    //             isset($parsed['data'])

    //             && is_array($parsed['data'])

    //         ) {

    //             $parsed = $parsed['data'];

    //         }



    //         $parsed = $this->normalizeParsedData(

    //             is_array($parsed) ? $parsed : []

    //         );



    //         $candidate = $parsed['candidate'];



    //         $email = $this->normalizeEmail(

    //             $candidate['email'] ?? null

    //         );



    //         $mobile = $this->normalizeMobile(

    //             $candidate['mobile_number'] ?? null

    //         );



    //         $existingCandidate = Candidate::query()

    //             ->where(

    //                 'organization_id',

    //                 $item->organization_id

    //             )

    //             ->where(function ($query) use ($email, $mobile) {

    //                 if ($email) {

    //                     $query->whereRaw(

    //                         'LOWER(email) = ?',

    //                         [$email]

    //                     );

    //                 }



    //                 if ($mobile) {

    //                     $email

    //                         ? $query->orWhere(

    //                             'mobile_number',

    //                             $mobile

    //                         )

    //                         : $query->where(

    //                             'mobile_number',

    //                             $mobile

    //                         );

    //                 }

    //             })

    //             ->first();



    //         /*

    //          * Check earlier items from the same batch. This keeps the first valid

    //          * item and classifies later items with the same email/mobile as duplicate.

    //          */

    //         $duplicateItem = ResumeImportItem::query()

    //             ->where('batch_id', $item->batch_id)

    //             ->where('id', '<', $item->id)

    //             ->whereIn(

    //                 'parse_status',

    //                 [

    //                     'ready',

    //                     'existing',

    //                     'duplicate',

    //                     'saved',

    //                 ]

    //             )

    //             ->where(function ($query) use ($email, $mobile) {

    //                 if ($email) {

    //                     $query->where(

    //                         'candidate_email',

    //                         $email

    //                     );

    //                 }



    //                 if ($mobile) {

    //                     $email

    //                         ? $query->orWhere(

    //                             'candidate_mobile',

    //                             $mobile

    //                         )

    //                         : $query->where(

    //                             'candidate_mobile',

    //                             $mobile

    //                         );

    //                 }

    //             })

    //             ->oldest('id')

    //             ->first();



    //         $requiredErrors = $this->requiredFieldErrors($parsed);



    //         $classification = 'new';

    //         $parseStatus = 'ready';

    //         $errorMessage = null;



    //         if ($existingCandidate) {

    //             $classification = 'existing';

    //             $parseStatus = 'existing';

    //             $errorMessage =

    //                 'Candidate already exists in ATS with the same email or mobile number.';

    //         } elseif ($duplicateItem) {

    //             $classification = 'duplicate';

    //             $parseStatus = 'duplicate';

    //             $errorMessage =

    //                 'Another resume in this batch has the same email or mobile number.';

    //         } elseif ($requiredErrors !== []) {

    //             $classification = 'error';

    //             $parseStatus = 'error';

    //             $errorMessage = implode(' ', $requiredErrors);

    //         }



    //         $item->update([

    //             'parse_status' => $parseStatus,

    //             'classification' => $classification,

    //             'parsed_data' => $parsed,

    //             'accuracy_matched' => (int) (

    //                 $parsed['accuracy_matched'] ?? 0

    //             ),

    //             'candidate_email' => $email,

    //             'candidate_mobile' => $mobile,

    //             'existing_candidate_id' => $existingCandidate?->id,

    //             'duplicate_item_id' => $duplicateItem?->id,

    //             'error_message' => $errorMessage,

    //             'parsed_at' => now(),

    //         ]);

    //     } catch (Throwable $e) {

    //         $item->update([

    //             'parse_status' => 'error',

    //             'classification' => 'error',

    //             'error_message' => $e->getMessage(),

    //             'parsed_at' => now(),

    //         ]);



    //         Log::error('Bulk resume parse failed.', [

    //             'batch_id' => $item->batch_id,

    //             'item_id' => $item->id,

    //             'message' => $e->getMessage(),

    //             'line' => $e->getLine(),

    //             'file' => $e->getFile(),

    //         ]);



    //         throw $e;

    //     } finally {

    //         /*

    //          * This runs after every completed attempt. Therefore the status API

    //          * can show 11.11%, 22.22%, etc. as individual resumes finish.

    //          */

    //         $this->refreshBatch($item->batch_id);

    //     }

    // }



    public function handle(

        ResumeParserService $resumeParserService

    ): void {

        $item = ResumeImportItem::query()->find($this->itemId);



        if (! $item) {

            return;

        }



        if (Cache::get('resume-import-cancelled:' . $item->batch_id)) {

            return;

        }



        // Already finalized item must never be counted twice.

        if (

            in_array(

                $item->parse_status,

                ['ready', 'existing', 'duplicate', 'saved', 'skipped'],

                true

            )

        ) {

            return;

        }



        try {

            $item->update([

                'parse_status' => 'processing',

                'error_message' => null,

            ]);



            $absolutePath = Storage::disk('public')->path(

                $item->stored_file_path

            );



            if (! is_file($absolutePath)) {

                throw new \RuntimeException(

                    'Stored resume file was not found.'

                );

            }



            $uploadedFile = new UploadedFile(

                $absolutePath,

                $item->original_file_name,

                mime_content_type($absolutePath) ?: null,

                null,

                true

            );



            $parsed = $resumeParserService->parse($uploadedFile);



            // Parsing may have been in progress when the recruiter discarded the batch.

            if (Cache::get('resume-import-cancelled:' . $item->batch_id)

                || !ResumeImportBatch::query()->whereKey($item->batch_id)->exists()) {

                return;

            }



            if (

                isset($parsed['data'])

                && is_array($parsed['data'])

            ) {

                $parsed = $parsed['data'];

            }



            /*

            * A resume may be readable at file level but still contain no usable

            * candidate information. Treat that as a file-level parsing failure,

            * skip only this resume and continue with the next queued item.

            */

            if (

                ! is_array($parsed)

                || $parsed === []

                || ! $this->hasUsableParsedResumeData($parsed)

            ) {

                throw new \RuntimeException(

                    'No usable candidate data could be parsed from the resume.'

                );

            }



            $parsed = $this->normalizeParsedData(

                is_array($parsed) ? $parsed : []

            );



            $candidate = $parsed['candidate'] ?? [];



            $email = $this->normalizeEmail(

                $candidate['email'] ?? null

            );



            $mobile = $this->normalizeMobile(

                $candidate['mobile_number'] ?? null

            );



            /*

            * Do not execute an empty where() group. If both identity values are

            * missing, the old query could accidentally return the first candidate

            * of the organization.

            */

            // if ($email && $mobile) {
            //     try {
            //         $workassistCheck = \Illuminate\Support\Facades\Http::withHeaders([
            //             'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
            //             'Accept' => 'application/json',
            //         ])->connectTimeout(5)->timeout(10)->post(
            //             rtrim((string) env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/candidate-check',
            //             ['email' => $email, 'mobile_number' => $mobile]
            //         );
            //     } catch (\Exception $e) {
            //         throw new \RuntimeException('Unable to verify candidate on Workassist. Please try again.');
            //     }

            //     $workassistExists = $workassistCheck->status() === 409
            //         && data_get($workassistCheck->json(), 'data.exists') === true;

            //     if (! $workassistExists && ($workassistCheck->status() !== 200
            //         || data_get($workassistCheck->json(), 'data.exists') !== false
            //         || data_get($workassistCheck->json(), 'data.can_create_candidate') !== true)) {
            //         throw new \RuntimeException('Unable to verify candidate on Workassist. Please try again.');
            //     }
            //     if ($workassistExists) {
            //         if (Cache::get('resume-import-cancelled:' . $item->batch_id)
            //             || !ResumeImportBatch::query()->whereKey($item->batch_id)->exists()) {
            //             return;
            //         }
            //         $item->update([
            //             'parse_status' => 'skipped',
            //             'classification' => 'skipped',
            //             'parsed_data' => null,
            //             'accuracy_matched' => 0,
            //             'candidate_email' => null,
            //             'candidate_mobile' => null,
            //             'existing_candidate_id' => null,
            //             'duplicate_item_id' => null,
            //             'error_message' => 'This candidate already exists on Workassist.',
            //             'parsed_at' => now(),
            //         ]);
            //         $this->incrementBatchProgress($item->batch_id, 'skipped');
            //         return;
            //     }
            // }

            $existingCandidate = null;



            if ($email || $mobile) {

                $existingCandidate = Candidate::query()

                    ->where('organization_id', $item->organization_id)

                    ->where(function ($query) use ($email, $mobile) {

                        if ($email) {

                            $query->whereRaw('LOWER(email) = ?', [$email]);

                        }



                        if ($mobile) {

                            $email

                                ? $query->orWhere('mobile_number', $mobile)

                                : $query->where('mobile_number', $mobile);

                        }

                    })

                    ->first();

            }



            if ($existingCandidate) {
                $importUser = \App\Models\User::find($item->created_by);
                $isSuperAdmin = $importUser && (
                    (int) $importUser->id === 1 || $importUser->hasRole('super-admin')
                );

             if (! $importUser) {
                    if (Cache::get('resume-import-cancelled:' . $item->batch_id)
                        || !ResumeImportBatch::query()->whereKey($item->batch_id)->exists()) {
                        return;
                    }

                    $item->update([
                        'parse_status' => 'skipped',
                        'classification' => 'skipped',
                        'parsed_data' => null,
                        'accuracy_matched' => 0,
                        'candidate_email' => null,
                        'candidate_mobile' => null,
                        'existing_candidate_id' => null,
                        'duplicate_item_id' => null,
                        'error_message' => 'Resume import user was not found.',
                        'parsed_at' => now(),
                    ]);
                    $this->incrementBatchProgress($item->batch_id, 'skipped');
                    return;
                }
            }

            /*

            * Required candidate fields for Ready status:

            * - full_name

            * - valid email

            * - valid 10-digit Indian mobile number

            *

            * Missing required values are NOT parser failures. Parsing is complete,

            * therefore parse_status remains ready, but classification becomes

            * needs_attention until recruiter corrects the missing/invalid details.

            */

            $requiredErrors = $this->requiredFieldErrors($parsed);



            $classification = $requiredErrors === []

                ? 'new'

                : 'needs_attention';



            if (Cache::get('resume-import-cancelled:' . $item->batch_id)

                || !ResumeImportBatch::query()->whereKey($item->batch_id)->exists()) {

                return;

            }



            $item->update([

                'parse_status' => 'ready',

                'classification' => $classification,

                'parsed_data' => $parsed,

                'accuracy_matched' => (int) (

                    $parsed['accuracy_matched'] ?? 0

                ),

                'candidate_email' => $email,

                'candidate_mobile' => $mobile,

                'existing_candidate_id' => $existingCandidate?->id,

                'duplicate_item_id' => null,

                'error_message' => $requiredErrors !== []

                    ? implode(' ', $requiredErrors)

                    : null,

                'parsed_at' => now(),

            ]);



            $this->incrementBatchProgress(

                $item->batch_id,

                $classification === 'new'

                    ? 'ready'

                    : 'needs_attention'

            );

        } catch (Throwable $e) {

            /*

            * A bad/unreadable/corrupt resume is an item-level problem, not a

            * batch-level problem. Mark it skipped, count it as processed and

            * continue with the next queued resume without retrying the same file.

            *

            * Infrastructure/database errors are still re-thrown so Laravel can

            * retry them normally.

            */

            if ($this->isSkippableResumeFailure($e)) {

                $alreadyFinal = in_array(

                    $item->parse_status,

                    ['ready', 'error', 'existing', 'duplicate', 'saved', 'skipped'],

                    true

                );



                $item->update([

                    'parse_status' => 'skipped',

                    'classification' => 'skipped',

                    'parsed_data' => null,

                    'accuracy_matched' => 0,

                    'candidate_email' => null,

                    'candidate_mobile' => null,

                    'existing_candidate_id' => null,

                    'duplicate_item_id' => null,

                    'error_message' => $e->getMessage(),

                    'parsed_at' => now(),

                ]);



                if (! $alreadyFinal) {

                    $this->incrementBatchProgress(

                        $item->batch_id,

                        'skipped'

                    );

                }



                Log::warning('Unreadable resume skipped during bulk parsing.', [

                    'batch_id' => $item->batch_id,

                    'item_id' => $item->id,

                    'file_name' => $item->original_file_name,

                    'message' => $e->getMessage(),

                    'line' => $e->getLine(),

                    'file' => $e->getFile(),

                ]);



                return;

            }



            /*

            * Unexpected/infrastructure failures keep the existing retry behavior.

            * Do not count them here because Laravel may retry this same job.

            */

            Log::error('Bulk resume parse attempt failed.', [

                'batch_id' => $item->batch_id,

                'item_id' => $item->id,

                'message' => $e->getMessage(),

                'line' => $e->getLine(),

                'file' => $e->getFile(),

            ]);



            throw $e;

        }

    }



    public function failed(Throwable $e): void

    {

        $item = ResumeImportItem::query()->find($this->itemId);



        if ($item) {

            $alreadyFinal = in_array(

                $item->parse_status,

                ['ready', 'error', 'existing', 'duplicate', 'saved', 'skipped'],

                true

            );



            $item->update([

                'parse_status' => 'error',

                'classification' => 'error',

                'error_message' => $e->getMessage(),

                'parsed_at' => now(),

            ]);



            if (! $alreadyFinal) {

                $this->incrementBatchProgress(

                    $item->batch_id,

                    'error'

                );

            }

        }



        Log::error('Bulk resume parse permanently failed.', [

            'item_id' => $this->itemId,

            'message' => $e->getMessage(),

        ]);

    }

    private function normalizeParsedData(array $parsed): array

    {

        $candidate = is_array($parsed['candidate'] ?? null)

            ? $parsed['candidate']

            : [];



        $professional = is_array(

            $parsed['professional_details'] ?? null

        )

            ? $parsed['professional_details']

            : [];



        /*

        * Strict resume parsing rule:

        * keep a value only when its shape/content matches the destination field.

        * If a value looks like a heading, address, education, summary, role, etc.

        * for the wrong field, store null instead of guessing.

        */

        $candidate['full_name'] = $this->sanitizeCandidateName(

            $candidate['full_name'] ?? null

        );



        $candidate['email'] = $this->normalizeEmail(

            isset($candidate['email'])

                ? (string) $candidate['email']

                : null

        );



        $candidate['mobile_number'] = $this->normalizeMobile(

            isset($candidate['mobile_number'])

                ? (string) $candidate['mobile_number']

                : null

        );



        $candidate['mobile_country_code'] =

            $candidate['mobile_number']

                ? '+91'

                : null;



        $candidate['current_location'] = $this->sanitizeCandidateLocation(

            $candidate['current_location'] ?? null

        );



        $candidate['notice_period'] = $this->sanitizeNoticePeriod(

            $candidate['notice_period'] ?? null

        );



        $candidate['gender'] = $this->sanitizeGender(

            $candidate['gender'] ?? null

        );



        $candidate['date_of_birth'] = $this->sanitizeDateOfBirth(

            $candidate['date_of_birth'] ?? null

        );



        $candidate['linkedin_profile'] = $this->sanitizeLinkedIn(

            $candidate['linkedin_profile'] ?? null

        );



        $candidate['current_ctc'] = $this->sanitizeMoneyAmount(

            $candidate['current_ctc'] ?? null

        );



        $candidate['current_ctc_currency'] =

            $candidate['current_ctc'] !== null

                ? $this->sanitizeCurrency(

                    $candidate['current_ctc_currency'] ?? 'INR'

                )

                : null;



        $candidate['current_ctc_unit'] =

            $candidate['current_ctc'] !== null

                ? $this->sanitizeCtcUnit(

                    $candidate['current_ctc_unit'] ?? 'LPA'

                )

                : null;



        $candidate['current_job_status'] = $this->sanitizeJobStatus(

            $candidate['current_job_status'] ?? null

        );



        $candidate['relocation_preference'] =

            $this->sanitizeRelocationPreference(

                $candidate['relocation_preference'] ?? null

            );



        /* System fields are not resume-derived and remain unchanged. */

        $candidate['source'] = $candidate['source'] ?? 'Resume Import';

        $candidate['status'] = $candidate['status'] ?? 'active';



        $professional['current_job_title'] = $this->sanitizeJobTitle(

            $professional['current_job_title'] ?? null

        );



        $professional['current_company'] = $this->sanitizeCompanyName(

            $professional['current_company'] ?? null

        );



        $professional['total_experience_year'] = $this->sanitizeExperienceYears(

            $professional['total_experience_year'] ?? 0

        );



        $professional['total_experience_month'] = $this->sanitizeExperienceMonths(

            $professional['total_experience_month'] ?? 0

        );



        $professional['relevant_experience_year'] = $this->sanitizeExperienceYears(

            $professional['relevant_experience_year'] ?? null

        );



        $professional['relevant_experience_month'] = $this->sanitizeExperienceMonths(

            $professional['relevant_experience_month'] ?? null

        );



        $professional['total_experience'] = $this->experienceAsDecimal(

            $professional['total_experience_year'],

            $professional['total_experience_month']

        );



        $professional['relevant_experience'] = $this->experienceAsDecimal(

            $professional['relevant_experience_year'],

            $professional['relevant_experience_month']

        );



        $professional['highest_education'] = $this->sanitizeEducation(

            $professional['highest_education'] ?? null

        );



        $professional['expected_ctc'] = $this->sanitizeMoneyAmount(

            $professional['expected_ctc'] ?? null

        );



        $professional['expected_ctc_currency'] =

            $professional['expected_ctc'] !== null

                ? $this->sanitizeCurrency(

                    $professional['expected_ctc_currency'] ?? 'INR'

                )

                : null;



        $professional['expected_ctc_unit'] =

            $professional['expected_ctc'] !== null

                ? $this->sanitizeCtcUnit(

                    $professional['expected_ctc_unit'] ?? 'LPA'

                )

                : null;



        $preferredLocations = $this->sanitizeLocationList(

            $parsed['preferred_locations'] ?? []

        );



        $professional['preferred_location'] =

            $preferredLocations !== []

                ? implode(', ', $preferredLocations)

                : null;



        $summary = $this->sanitizeSummary(

            $parsed['summary'] ?? null,

            $candidate,

            $professional

        );



        $skills = $this->sanitizeSkills(

            $parsed['skills'] ?? []

        );



        $employmentHistory = $this->sanitizeEmploymentHistory(

            $parsed['employment_history'] ?? []

        );



        /*

        * Current job/company must come only from an explicitly current

        * employment record. Never use an older job as the current job.

        */

        $currentEmployment = collect($employmentHistory)

            ->first(

                static fn (array $row): bool =>

                    ($row['is_current'] ?? false) === true

            );



        if (is_array($currentEmployment)) {

            $professional['current_job_title'] =

                $this->sanitizeJobTitle(

                    $currentEmployment['job_title'] ?? null

                );



            $professional['current_company'] =

                $this->sanitizeCompanyName(

                    $currentEmployment['company_name'] ?? null

                );

        } else {

            $professional['current_job_title'] = null;

            $professional['current_company'] = null;



            if (

                ($candidate['current_job_status'] ?? null)

                === 'Employed'

            ) {

                $candidate['current_job_status'] = null;

            }

        }



        $education = is_array($parsed['education'] ?? null)

            ? $parsed['education']

            : [];



        $certifications = is_array($parsed['certifications'] ?? null)

            ? $parsed['certifications']

            : [];



        $normalized = [

            'candidate' => $candidate,

            'professional_details' => $professional,

            'summary' => $summary,

            'skills' => $skills,

            'tags' => collect($parsed['tags'] ?? [])

                ->filter(fn ($value) => is_scalar($value) && trim((string) $value) !== '')

                ->map(fn ($value) => trim((string) $value))

                ->unique()

                ->values()

                ->all(),

            'education' => $education,

            'employment_history' => $employmentHistory,

            'certifications' => $certifications,

            'preferred_locations' => $preferredLocations,

        ];



        /*

        * Needs Attention is based ONLY on required candidate fields.

        * Optional resume fields may remain null without blocking Ready status.

        */

        $attentionFields =

            $this->requiredAttentionFields(

                $normalized

            );



        $normalized['needs_attention'] =

            $attentionFields !== [];



        $normalized['attention_fields'] =

            $attentionFields;



        $normalized['accuracy_matched'] =

            $this->calculateSanitizedAccuracy($normalized);



        return $normalized;

    }

    private function sanitizeCandidateName(mixed $value): ?string

    {

        if (! is_scalar($value)) {

            return null;

        }



        $name = trim(

            preg_replace('/\s+/u', ' ', (string) $value) ?? (string) $value

        );



        $name = preg_replace(

            '/^(?:candidate\s+name|full\s+name|name)\s*[:\\-]?\s*/i',

            '',

            $name

        ) ?? $name;



        $name = trim($name, " \t\n\r\0\x0B,;|:-");



        if ($name === '' || mb_strlen($name) > 60) {

            return null;

        }



        if (

            str_contains($name, '@')

            || preg_match('/https?:\/\/|www\\.|linkedin/i', $name)

            || preg_match('/\d/u', $name)

            || str_contains($name, ',')

            || str_contains($name, '|')

            || str_contains($name, ':')

            || preg_match('/[!?]/u', $name)

        ) {

            return null;

        }



        /*

        * Reject business/designation text aggressively. Common OCR spelling

        * mistakes are included because values such as "ICICI Deputy Maner"

        * must never become a candidate name.

        */

        if (preg_match(

            '/\b(?:'

            . 'summary|profile|objective|resume|curriculum|vitae|information|details'

            . '|skill|skills|capability|capabilities|competency|competencies|expertise|strength|strengths'

            . '|experience|employment|career|professional|education|educational|academic|qualification'

            . '|certification|certifications|project|projects|achievement|achievements|declaration'

            . '|responsibility|responsibilities|preferred|preference|location|relocation|contact'

            . '|customer|customers|query|queries|defined|tats?|tat|within|service|services|support'

            . '|management|business|development|operations|operation|sales|marketing|finance|banking'

            . '|relationship|portfolio|technical|functional|administration|recruitment|wealth'

            . '|manager|maneger|manger|maner|deputy|developer|engineer|analyst|executive|officer|head'

            . '|consultant|specialist|associate|director|lead|architect|administrator|coordinator'

            . '|representative|recruiter|accountant|intern|trainee|president|assistant|supervisor'

            . '|branch|cluster|regional|region|area|designation|role'

            . '|bank|limited|ltd|pvt|private|company|corporation|corp|technologies|technology'

            . '|solutions|industries|enterprise|enterprises|consulting|consultancy|infotech'

            . '|software|systems|group|insurance|university|college|institute|school'

            . '|icici|hdfc|axis|sbi|rbl|kotak|ujjivan|idfc|hsbc|citibank|camscanner|scanned'

            . ')\b/i',

            $name

        )) {

            return null;

        }



        $words = preg_split('/\s+/u', $name) ?: [];



        if (count($words) < 2 || count($words) > 5) {

            return null;

        }



        if (! preg_match(

            "/^[\\p{L}][\\p{L}.'-]*(?:\\s+[\\p{L}][\\p{L}.'-]*){1,4}$/u",

            $name

        )) {

            return null;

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

                return null;

            }

        }



        if ($connectorCount >= 2) {

            return null;

        }



        return mb_convert_case($name, MB_CASE_TITLE, 'UTF-8');

    }

    private function sanitizeCandidateLocation(mixed $value): ?string

    {

        if (! is_scalar($value)) {

            return null;

        }



        $location = trim(

            preg_replace('/\s+/u', ' ', (string) $value) ?? (string) $value,

            " \t\n\r\0\x0B,;|:-"

        );



        if ($location === '' || mb_strlen($location) > 80) {

            return null;

        }



        if (

            str_contains($location, '@')

            || preg_match('/https?:\/\/|www\\./i', $location)

            || preg_match('/[!?;]/', $location)

            || preg_match('/\b(?:\\+?91[\s().-]*)?[6-9](?:[\s().-]*\d){9}\b/', $location)

        ) {

            return null;

        }



        /* Full postal addresses/pincodes are not current_location values. */

        if (

            preg_match('/\b\d{5,6}\b/', $location)

            || preg_match('/\b(?:road|rd\\.?|street|st\\.?|lane|ln\\.?|sector|block|flat|apartment|tower|building|society|house|plot)\b/i', $location)

        ) {

            return null;

        }



        $words = preg_split('/\s+/u', $location) ?: [];



        if (count($words) > 6) {

            return null;

        }



        if (preg_match(

            '/\b(?:summary|objective|profile|experience|skills|responsible|responsibilities|solving|decision|drive|success|leading|managing|managed|developing|working|professional|regional|business|career|mba|bba|bca|mca|bcom|m\\.?com|btech|mtech|finance|marketing|commerce|engineering|university|college|institute|school|degree|diploma|education|manager|executive|officer|bank|company)\b/i',

            $location

        )) {

            return null;

        }



        if (! preg_match(

            "/^[\\p{L}][\\p{L}\\s,.'()\/\\\\&-]*$/u",

            $location

        )) {

            return null;

        }



        return $location;

    }





    private function sanitizeNoticePeriod(mixed $value): ?string

    {

        if (! is_scalar($value)) {

            return null;

        }



        $value = trim((string) $value);



        if ($value === '') {

            return null;

        }



        if (preg_match('/\bimmediate(?:ly)?\b/i', $value)) {

            return 'Immediate';

        }



        if (preg_match('/^(\d{1,3})\s*(days?|weeks?|months?)$/i', $value, $matches)) {

            $number = (int) $matches[1];



            if ($number <= 0 || $number > 365) {

                return null;

            }



            return $number . ' ' . ucfirst(strtolower($matches[2]));

        }



        return null;

    }



    private function sanitizeGender(mixed $value): ?string

    {

        if (! is_scalar($value)) {

            return null;

        }



        return match (strtolower(trim((string) $value))) {

            'male' => 'Male',

            'female' => 'Female',

            'other' => 'Other',

            default => null,

        };

    }



    private function sanitizeDateOfBirth(mixed $value): ?string

    {

        if (! is_scalar($value)) {

            return null;

        }



        $value = trim((string) $value);



        if ($value === '') {

            return null;

        }



        try {

            $date = new \DateTimeImmutable($value);

            $year = (int) $date->format('Y');

            $currentYear = (int) now()->format('Y');



            if ($year < 1940 || $year > ($currentYear - 15)) {

                return null;

            }



            return $date->format('Y-m-d');

        } catch (\Throwable) {

            return null;

        }

    }



    private function sanitizeLinkedIn(mixed $value): ?string

    {

        if (! is_scalar($value)) {

            return null;

        }



        $value = trim((string) $value);



        if (! preg_match('/^(?:https?:\/\/)?(?:www\\.)?linkedin\\.com\/in\/[a-zA-Z0-9_%\\-]+\/?$/i', $value)) {

            return null;

        }



        return str_starts_with(strtolower($value), 'http')

            ? $value

            : 'https\://' . $value;

    }



    private function sanitizeMoneyAmount(mixed $value): ?float

    {

        if ($value === null || $value === '' || ! is_numeric($value)) {

            return null;

        }



        $amount = (float) $value;



        return $amount > 0 && $amount <= 100000000

            ? $amount

            : null;

    }



    private function sanitizeCurrency(mixed $value): ?string

    {

        if (! is_scalar($value)) {

            return null;

        }



        $value = strtoupper(trim((string) $value));



        return in_array($value, ['INR', 'USD', 'AED', 'GBP', 'EUR'], true)

            ? $value

            : null;

    }



    private function sanitizeCtcUnit(mixed $value): ?string

    {

        if (! is_scalar($value)) {

            return null;

        }



        $value = strtoupper(trim((string) $value));



        return in_array($value, ['LPA', 'MONTHLY', 'ANNUAL'], true)

            ? $value

            : null;

    }



    private function sanitizeJobStatus(mixed $value): ?string

    {

        if (! is_scalar($value)) {

            return null;

        }



        $normalized = strtolower(trim((string) $value));



        return match ($normalized) {

            'employed' => 'Employed',

            'unemployed' => 'Unemployed',

            'self employed', 'self-employed' => 'Self Employed',

            'fresher' => 'Fresher',

            'student' => 'Student',

            default => null,

        };

    }



    private function sanitizeRelocationPreference(mixed $value): ?string

    {

        if (! is_scalar($value)) {

            return null;

        }



        $value = trim((string) $value);



        if (preg_match('/\b(?:open|willing)\s+to\s+relocate\b/i', $value)) {

            return 'Open to Relocate';

        }



        if (preg_match('/\bnot\s+(?:open|willing)\s+to\s+relocate\b/i', $value)) {

            return 'Not Open to Relocate';

        }



        return null;

    }

    private function sanitizeJobTitle(mixed $value): ?string

    {

        if (! is_scalar($value)) {

            return null;

        }



        $value = trim(

            preg_replace('/\s+/u', ' ', (string) $value) ?? (string) $value,

            " \t\n\r\0\x0B|,;:-"

        );



        if ($value === '' || mb_strlen($value) > 100) {

            return null;

        }



        $words = preg_split('/\s+/u', $value) ?: [];



        if (

            str_contains($value, '@')

            || preg_match('/https?:\/\/|www\\./i', $value)

            || preg_match('/^[•*▪●]/u', $value)

            || preg_match('/^[\d\s\\-\/.]+$/', $value)

            || preg_match('/\b(?:19|20)\d{2}\b/', $value)

            || preg_match('/\b(?:summary|objective|education|university|college|school|degree|diploma|address|location|mobile|email|phone|dob|certification|achievement|award|responsibilities|skills|project)\b/i', $value)

            || count($words) > 10

            || ! preg_match('/\p{L}/u', $value)

        ) {

            return null;

        }



        /* A pure organization line should not become a role. */

        $hasOrganizationSignal = preg_match(

            '/\b(?:bank|limited|ltd|pvt|private|company|corp|corporation|technologies|technology|solutions|services|industries|enterprise|group|insurance|finance|financial|consulting|consultancy|infotech|software|systems)\b/i',

            $value

        ) === 1;



        $hasRoleSignal = preg_match(

            '/\b(?:manager|deputy|developer|engineer|analyst|executive|officer|head|consultant|specialist|associate|director|lead|architect|administrator|coordinator|representative|recruiter|intern|trainee|president|assistant|supervisor|relationship|branch|cluster|regional|sales|marketing|operations|accountant)\b/i',

            $value

        ) === 1;



        if ($hasOrganizationSignal && ! $hasRoleSignal) {

            return null;

        }



        return $value;

    }

    private function sanitizeCompanyName(mixed $value): ?string

    {

        if (! is_scalar($value)) {

            return null;

        }



        $value = trim(

            preg_replace('/\s+/u', ' ', (string) $value) ?? (string) $value,

            " \t\n\r\0\x0B|,;:-"

        );



        if ($value === '' || mb_strlen($value) > 140) {

            return null;

        }



        $words = preg_split('/\s+/u', $value) ?: [];



        if (

            str_contains($value, '@')

            || preg_match('/https?:\/\/|www\\./i', $value)

            || preg_match('/^[•*▪●]/u', $value)

            || preg_match('/^[\d\s\\-\/.]+$/', $value)

            || preg_match('/\b(?:19|20)\d{2}\b/', $value)

            || preg_match('/\b(?:summary|objective|education|skills|experience|degree|diploma|mobile|email|phone|dob|achievement|award|responsibilities|project)\b/i', $value)

            || count($words) > 14

            || ! preg_match('/\p{L}/u', $value)

        ) {

            return null;

        }



        $hasDesignationSignal = preg_match(

            '/\b(?:manager|deputy|executive|officer|engineer|developer|analyst|consultant|specialist|associate|director|lead|head|president|recruiter|coordinator|administrator|sales|marketing|relationship|supervisor|assistant|branch|cluster|regional)\b/i',

            $value

        ) === 1;



        $hasOrganizationSignal = preg_match(

            '/\b(?:bank|limited|ltd|pvt|private|company|corp|corporation|technologies|technology|solutions|services|industries|enterprise|group|insurance|finance|financial|consulting|consultancy|infotech|software|systems|university|college|institute)\b/i',

            $value

        ) === 1;



        /* Known brands are also valid organization signals without a suffix. */

        $hasKnownBrand = preg_match(

            '/\b(?:icici|hdfc|axis|sbi|rbl|kotak|ujjivan|idfc|hsbc|citibank|tata|reliance|infosys|wipro|accenture|cognizant|capgemini|deloitte|amazon|google|microsoft)\b/i',

            $value

        ) === 1;



        if ($hasDesignationSignal && ! $hasOrganizationSignal && ! $hasKnownBrand) {

            return null;

        }



        return $value;

    }





    private function sanitizeExperienceYears(mixed $value): ?int

    {

        if ($value === null || $value === '' || ! is_numeric($value)) {

            return null;

        }



        $years = (int) $value;



        return $years >= 0 && $years <= 60

            ? $years

            : null;

    }



    private function sanitizeExperienceMonths(mixed $value): ?int

    {

        if ($value === null || $value === '' || ! is_numeric($value)) {

            return null;

        }



        $months = (int) $value;



        return $months >= 0 && $months <= 11

            ? $months

            : null;

    }



    private function sanitizeEducation(mixed $value): ?string

    {

        if (! is_scalar($value)) {

            return null;

        }



        $value = trim((string) $value);



        if ($value === '') {

            return null;

        }



        /*

        * Store only the minimum canonical qualification.

        * Example:

        * "MBA, 2011 - Brindavan College Bangalore..." -> "MBA"

        */

        $degrees = [

            '/\b(?:Ph\\.?\s?D|Doctorate|Doctor of Philosophy)\b/i' => 'PhD',

            '/\b(?:M\\.?\s?Tech|Master of Technology)\b/i' => 'M.Tech',

            '/\b(?:MBA|Master of Business Administration)\b/i' => 'MBA',

            '/\b(?:MCA|Master of Computer Applications?)\b/i' => 'MCA',

            '/\b(?:M\\.?\s?Sc|Master of Science)\b/i' => 'M.Sc',

            '/\b(?:M\\.?\s?Com|Master of Commerce)\b/i' => 'M.Com',

            '/\b(?:M\\.?\s?A|Master of Arts)\b/i' => 'M.A',

            '/\b(?:B\\.?\s?Tech|Bachelor of Technology)\b/i' => 'B.Tech',

            '/\b(?:B\\.?\s?E|Bachelor of Engineering)\b/i' => 'B.E',

            '/\b(?:BCA|Bachelor of Computer Applications?)\b/i' => 'BCA',

            '/\b(?:BBA|Bachelor of Business Administration)\b/i' => 'BBA',

            '/\b(?:B\\.?\s?Sc|Bachelor of Science)\b/i' => 'B.Sc',

            '/\b(?:B\\.?\s?Com|Bachelor of Commerce)\b/i' => 'B.Com',

            '/\b(?:B\\.?\s?A|Bachelor of Arts)\b/i' => 'B.A',

            '/\b(?:LLM|Master of Laws?)\b/i' => 'LLM',

            '/\b(?:LLB|Bachelor of Laws?)\b/i' => 'LLB',

            '/\bDiploma\b/i' => 'Diploma',

            '/\b(?:12th|XII|Higher Secondary|HSC)\b/i' => '12th',

            '/\b(?:10th|X|Secondary|SSC)\b/i' => '10th',

        ];



        foreach ($degrees as $pattern => $canonical) {

            if (preg_match($pattern, $value)) {

                return $canonical;

            }

        }



        return null;

    }



    private function sanitizeSummary(

        mixed $value,

        array $candidate,

        array $professional

    ): ?string {

        if (! is_scalar($value)) {

            return null;

        }



        $value = trim(preg_replace('/\s+/', ' ', (string) $value) ?? (string) $value);



        if (mb_strlen($value) < 30 || mb_strlen($value) > 2500) {

            return null;

        }



        $comparisonValues = array_filter([

            $candidate['full_name'] ?? null,

            $candidate['current_location'] ?? null,

            $professional['current_job_title'] ?? null,

            $professional['current_company'] ?? null,

            $professional['highest_education'] ?? null,

        ]);



        foreach ($comparisonValues as $comparison) {

            if (strcasecmp(trim((string) $comparison), $value) === 0) {

                return null;

            }

        }



        if (preg_match('/^(?:summary|profile|objective|skills|experience|education)$/i', $value)) {

            return null;

        }



        return $value;

    }

    private function sanitizeSkills(mixed $values): array

    {

        if (! is_array($values)) {

            return [];

        }



        return collect($values)

            ->filter(fn ($value) => is_scalar($value))

            ->map(function ($value): string {

                $value = trim((string) $value);

                $value = preg_replace('/^[\s•*▪●■◆►➢✓✔.\\-:]+/u', '', $value) ?? $value;

                $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

                return trim($value, " \t\n\r\0\x0B,;|:-");

            })

            ->filter(function (string $value): bool {

                if (

                    $value === ''

                    || mb_strlen($value) > 60

                    || str_contains($value, '@')

                    || preg_match('/https?:\/\/|www\\.|linkedin/i', $value)

                    || preg_match('/(?:\\+?91[\s().-]*)?[6-9](?:[\s().-]*\d){9}/', $value)

                    || preg_match('/\b(?:19|20)\d{2}\b/', $value)

                    || preg_match('/\b\d+%/', $value)

                    || preg_match('/[.!?]$/u', $value)

                ) {

                    return false;

                }



                $words = preg_split('/\s+/u', $value) ?: [];

                if (count($words) > 6) {

                    return false;

                }



                if (preg_match(

                    '/\b(?:phone|mobile|email|name|address|resume|profile|summary|objective|experience|education|achievement|award|contest|trophy|quarter|resulting|averaging|ensuring|identifying|managed|manage|assisted|collaborated|developed|delivered|generated|resolved|worked|working|handled|responsible|responsibility|responsibilities|inquiries|opportunities|reports|metrics|university|college|institute)\b/i',

                    $value

                )) {

                    return false;

                }



                if (preg_match(

                    '/\b(?:bank|limited|ltd|pvt|private|company|corporation|corp|industries|enterprise|insurance)\b/i',

                    $value

                )) {

                    return false;

                }



                return preg_match('/\p{L}/u', $value) === 1;

            })

            ->unique(fn ($value) => mb_strtolower($value, 'UTF-8'))

            ->values()

            ->all();

    }





    private function sanitizeLocationList(mixed $values): array

    {

        if (! is_array($values)) {

            return [];

        }



        return collect($values)

            ->map(fn ($value) => $this->sanitizeCandidateLocation($value))

            ->filter()

            ->unique(fn ($value) => strtolower($value))

            ->values()

            ->all();

    }



    private function sanitizeEmploymentHistory(mixed $history): array

    {

        if (! is_array($history)) {

            return [];

        }



        $result = [];



        foreach ($history as $row) {

            if (! is_array($row)) {

                continue;

            }



            $company = $this->sanitizeCompanyName($row['company_name'] ?? null);

            $title = $this->sanitizeJobTitle($row['job_title'] ?? null);

            $start = $this->sanitizeEmploymentDate($row['start_date'] ?? null, false);

            $end = $this->sanitizeEmploymentDate($row['end_date'] ?? null, true);



            if (! $company || ! $title || ! $start || ! $end) {

                continue;

            }



            $description = null;



            if (is_scalar($row['description'] ?? null)) {

                $candidateDescription = trim(

                    preg_replace('/\s+/', ' ', (string) $row['description'])

                    ?? (string) $row['description']

                );



                if (

                    $candidateDescription !== ''

                    && mb_strlen($candidateDescription) <= 5000

                ) {

                    $description = $candidateDescription;

                }

            }



            $result[] = [

                'company_name' => $company,

                'job_title' => $title,

                'start_date' => $start,

                'end_date' => $end,

                'is_current' => preg_match('/\b(?:present|current|till\s+date|ongoing|now)\b/i', $end) === 1,

                'location' => $this->sanitizeCandidateLocation($row['location'] ?? null),

                'description' => $description,

            ];

        }



        return $result;

    }



    private function sanitizeEmploymentDate(mixed $value, bool $allowCurrent): ?string

    {

        if (! is_scalar($value)) {

            return null;

        }



        $value = trim((string) $value);



        if ($value === '') {

            return null;

        }



        if (

            $allowCurrent

            && preg_match('/^(?:present|current|till\s+date|ongoing|now)$/i', $value)

        ) {

            return $value;

        }



        if (preg_match('/^(?:(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)\s+(?:19|20)\d{2}|\d{1,2}[\/\\-](?:19|20)\d{2}|(?:19|20)\d{2})$/i', $value)) {

            return $value;

        }



        return null;

    }



    private function attentionFields(array $parsed): array

    {

        $candidate =

            $parsed['candidate']

            ?? [];



        $professional =

            $parsed['professional_details']

            ?? [];



        $fields = [

            'full_name' =>

                $candidate['full_name']

                ?? null,



            'email' =>

                $candidate['email']

                ?? null,



            'mobile_number' =>

                $candidate['mobile_number']

                ?? null,



            'current_location' =>

                $candidate['current_location']

                ?? null,



            'notice_period' =>

                $candidate['notice_period']

                ?? null,



            'gender' =>

                $candidate['gender']

                ?? null,



            'date_of_birth' =>

                $candidate['date_of_birth']

                ?? null,



            'linkedin_profile' =>

                $candidate['linkedin_profile']

                ?? null,



            'current_ctc' =>

                $candidate['current_ctc']

                ?? null,



            'current_job_title' =>

                $professional['current_job_title']

                ?? null,



            'current_company' =>

                $professional['current_company']

                ?? null,



            'total_experience' =>

                $professional['total_experience']

                ?? null,



            'relevant_experience' =>

                $professional['relevant_experience']

                ?? null,



            'highest_education' =>

                $professional['highest_education']

                ?? null,



            'expected_ctc' =>

                $professional['expected_ctc']

                ?? null,



            'preferred_location' =>

                $professional['preferred_location']

                ?? null,

        ];



        return collect($fields)

            ->filter(

                static fn ($value) =>

                    $value === null

                    ||

                    $value === ''

                    ||

                    $value === []

            )

            ->keys()

            ->values()

            ->all();

    }





    private function requiredAttentionFields(array $parsed): array

    {

        return CandidateBulkFieldRules::missingFields($parsed);

    }



    private function calculateSanitizedAccuracy(array $data): int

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

            $candidate['current_ctc'] ?? null,

            $candidate['current_job_status'] ?? null,

            $candidate['relocation_preference'] ?? null,

            $professional['current_job_title'] ?? null,

            $professional['current_company'] ?? null,

            $professional['total_experience_year'] ?? null,

            $professional['highest_education'] ?? null,

            $professional['expected_ctc'] ?? null,

            $data['summary'] ?? null,

            ! empty($data['skills']) ? $data['skills'] : null,

            ! empty($data['employment_history']) ? $data['employment_history'] : null,

            ! empty($data['preferred_locations']) ? $data['preferred_locations'] : null,

        ];



        $matched = collect($fields)

            ->filter(fn ($value) => $value !== null && $value !== '' && $value !== [] && $value !== false)

            ->count();



        return (int) round(($matched / count($fields)) * 100);

    }



    private function requiredFieldErrors(array $parsed): array

    {

        return collect(CandidateBulkFieldRules::errors($parsed))

            ->flatten()

            ->values()

            ->all();

    }



    private function normalizeEmail(?string $email): ?string

    {

        $email = strtolower(trim((string) $email));

        $email = preg_replace('/^[^a-z0-9]+/i', '', $email) ?? $email;

        $email = rtrim($email, ".,;:|)]}> ");



        if (

            $email === ''

            || ! preg_match('/^[a-z0-9]/i', $email)

           || ! filter_var($email, FILTER_VALIDATE_EMAIL)
|| ! preg_match('/@[^@\s]+\.(?!www$)[a-z]{2,63}$/iD', $email)

        ) {

            return null;

        }



        [$local, $domain] = array_pad(explode('@', $email, 2), 2, null);



        if (

            ! is_string($local)

            || ! is_string($domain)

            || $local === ''

            || $domain === ''

            || str_starts_with($local, '.')

            || str_ends_with($local, '.')

            || str_contains($local, '..')

            || str_contains($domain, '..')

        ) {

            return null;

        }



        return $email;

    }

    private function normalizeMobile(?string $mobile): ?string

    {

       if (preg_match('/[^0-9+().\s-]/', (string) $mobile)) {
    return null;
}

$mobile = preg_replace('/\D+/', '', (string) $mobile);



        if (! is_string($mobile) || $mobile === '') {

            return null;

        }



        if (strlen($mobile) === 13 && str_starts_with($mobile, '0091')) {

            $mobile = substr($mobile, 4);

        } elseif (strlen($mobile) === 12 && str_starts_with($mobile, '91')) {

            $mobile = substr($mobile, 2);

        } elseif (strlen($mobile) === 11 && str_starts_with($mobile, '0')) {

            $mobile = substr($mobile, 1);

        }



        return preg_match('/^[6-9][0-9]{9}$/', $mobile)

            ? $mobile

            : null;

    }





    private function experienceAsDecimal(

        mixed $years,

        mixed $months

    ): ?float {

        if ($years === null && $months === null) {

            return null;

        }



        return round(

            ((int) $years) + (((int) $months) / 12),

            2

        );

    }



    private function hasUsableParsedResumeData(array $parsed): bool

    {

        $candidate = is_array(

            $parsed['candidate'] ?? null

        )

            ? $parsed['candidate']

            : [];



        $professional = is_array(

            $parsed['professional_details'] ?? null

        )

            ? $parsed['professional_details']

            : [];



        $values = [

            $candidate['full_name'] ?? null,

            $candidate['email'] ?? null,

            $candidate['mobile_number'] ?? null,

            $candidate['current_location'] ?? null,

            $professional['current_job_title'] ?? null,

            $professional['current_company'] ?? null,

            $professional['highest_education'] ?? null,

            $parsed['summary'] ?? null,

        ];



        foreach ($values as $value) {

            if (

                is_scalar($value)

                && trim((string) $value) !== ''

            ) {

                return true;

            }

        }



        if (

            ! empty($parsed['skills'])

            && is_array($parsed['skills'])

        ) {

            return true;

        }



        if (

            ! empty($parsed['employment_history'])

            && is_array($parsed['employment_history'])

        ) {

            return true;

        }



        if (

            ! empty($parsed['education'])

            && is_array($parsed['education'])

        ) {

            return true;

        }



        return false;

    }



    private function isSkippableResumeFailure(Throwable $e): bool

    {

        $message = strtolower(trim($e->getMessage()));

        $file = strtolower(

            str_replace('\\\\', '/', $e->getFile())

        );



        /*

        * Explicit per-resume content/extraction failures. These should never

        * stop the remaining resumes in a bulk import.

        */

        $messagePatterns = [

            'no readable text was found in the resume',

            'no usable candidate data could be parsed from the resume',

            'unsupported resume format',

            'unable to convert doc resume',

            'converted docx file was not found',

            'resume could not be uploaded',

            'stored resume file was not found',

            'unable to parse',

            'could not parse',

            'failed to parse',

            'invalid pdf',

            'malformed pdf',

            'pdf is encrypted',

            'password protected',

            'document is empty',

            'empty document',

            'corrupt document',

            'corrupted document',

        ];



        foreach ($messagePatterns as $pattern) {

            if (str_contains($message, $pattern)) {

                return true;

            }

        }



        /*

        * Exceptions originating inside resume extraction/parsing libraries are

        * treated as file-specific failures. Database/queue/framework failures do

        * not match these paths and therefore keep the existing retry behavior.

        */

        $parserPaths = [

            '/app/services/resumeparserservice.php',

            '/app/services/resumetextextractorservice.php',

            '/app/services/resumeparsing/',

            '/vendor/smalot/pdfparser/',

            '/vendor/phpoffice/phpword/',

        ];



        foreach ($parserPaths as $parserPath) {

            if (str_contains($file, $parserPath)) {

                return true;

            }

        }



        return false;

    }



    private function incrementBatchProgress(

        int $batchId,

        string $finalStatus

    ): void {

        $updates = [

            'processed_resumes' => DB::raw(

                'LEAST(total_resumes, processed_resumes + 1)'

            ),

        ];



        if ($finalStatus === 'ready') {

            $updates['ready_resumes'] = DB::raw(

                'ready_resumes + 1'

            );

        } elseif ($finalStatus === 'error') {

            $updates['error_resumes'] = DB::raw(

                'error_resumes + 1'

            );

        } elseif ($finalStatus === 'skipped') {

            $updates['skipped_resumes'] = DB::raw(

                'skipped_resumes + 1'

            );

        }



        ResumeImportBatch::query()

            ->whereKey($batchId)

            ->update($updates);



        /*

       |--------------------------------------------------------------------------

       | Chunk Upload Safe Finalization

       |--------------------------------------------------------------------------

       |

       | A batch must NOT become parsed just because all currently uploaded

       | resumes have finished. More chunks may still be on the way.

       |

       | upload_completed_at is set only by the final upload request.

       */

        ResumeImportBatch::query()

            ->whereKey($batchId)

            ->where('status', '!=', 'saving')

            ->whereNotNull('upload_completed_at')

            ->whereColumn('processed_resumes', '>=', 'total_resumes')

            ->update([

                'status' => 'parsed',

                'completed_at' => DB::raw(

                    'COALESCE(completed_at, CURRENT_TIMESTAMP)'

                ),

            ]);

    }

}