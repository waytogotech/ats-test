<?php

namespace App\Jobs;

use App\Models\Candidates\Candidate;
use App\Models\Candidates\CandidateProfessionalDetail;
use App\Models\Candidates\CandidateResume;
use App\Models\Candidates\CandidateSkill;
use App\Models\Candidates\CandidateTag;
use App\Models\Candidates\ResumeImportBatch;
use App\Models\Candidates\ResumeImportItem;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Services\Candidates\CandidateBulkFieldRules;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

class SaveResumeImportBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 3600;

    public function __construct(
        public int $batchId,
        public array $itemIds = []
    ) {
        $this->onQueue('resume-imports');
    }

    public function handle(): void
    {
        $batch = ResumeImportBatch::query()->findOrFail($this->batchId);

        $batch->update([
            'status' => 'saving',
            'save_started_at' => $batch->save_started_at ?? now(),
            'save_completed_at' => null,
            'failure_message' => null,
        ]);

        $query = ResumeImportItem::query()
            ->where('batch_id', $batch->id)
            ->where('classification', 'new')
            ->where('parse_status', 'ready');

        if ($this->itemIds !== []) {
            $query->whereIn('id', $this->itemIds);
        }

        $query->orderBy('id')->chunkById(200, function ($items) use ($batch) {
            foreach ($items as $item) {
                try {
                    $this->saveItem($batch, $item);
                } catch (Throwable $e) {
                    $item->update([
                        'parse_status' => 'error',
                        'classification' => 'error',
                        'existing_candidate_id' => null,
                        'duplicate_item_id' => null,
                        'error_message' => $e->getMessage(),
                    ]);

                    Log::error('Bulk resume item save failed.', [
                        'batch_id' => $batch->id,
                        'item_id' => $item->id,
                        'message' => $e->getMessage(),
                        'line' => $e->getLine(),
                        'file' => $e->getFile(),
                    ]);
                }
            }
        });

        /*
        |--------------------------------------------------------------------------
        | Cleanup after the save process finishes
        |--------------------------------------------------------------------------
        |
        | Only successfully saved resume-import items are retained. Mistake,
        | duplicate, existing, skipped and save-failed items are permanently
        | removed from ats_resume_import_items and their temporary files are
        | deleted from public storage.
        |
        */
        $this->deleteUnimportedItems($batch->id);

        $this->refreshBatch($batch->id, true);
    }

    // private function saveItem(
    //     ResumeImportBatch $batch,
    //     ResumeImportItem $item
    // ): void {
    //     $parsed = $item->parsed_data ?? [];
    //     $candidateData = $parsed['candidate'] ?? [];
    //     $professional = $parsed['professional_details'] ?? [];

    //     $fullName = trim((string) ($candidateData['full_name'] ?? ''));
    //     $email = strtolower(trim((string) ($candidateData['email'] ?? '')));
    //     $mobileCountryCode = trim((string) ($candidateData['mobile_country_code'] ?? '+91'));
    //     $mobileNumber = $this->normalizeMobileNumber(
    //         $candidateData['mobile_number'] ?? null
    //     );

    //     if ($fullName === '') {
    //         throw new RuntimeException('Required parsed field full_name is missing.');
    //     }

    //     if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    //         throw new RuntimeException('A valid candidate email is required.');
    //     }

    //     if (! preg_match('/^[6-9][0-9]{9}$/', $mobileNumber)) {
    //         throw new RuntimeException('Candidate mobile number must be a valid 10 digit number.');
    //     }

    //     DB::transaction(function () use (
    //         $batch,
    //         $item,
    //         $parsed,
    //         $candidateData,
    //         $professional,
    //         $fullName,
    //         $email,
    //         $mobileCountryCode,
    //         $mobileNumber
    //     ) {
    //         /*
    //         |------------------------------------------------------------------
    //         | Final duplicate protection against ats_candidates
    //         |------------------------------------------------------------------
    //         |
    //         | This check runs immediately before Candidate::create(). It protects
    //         | against another request/job creating the same candidate after the
    //         | controller performed its earlier duplicate check.
    //         |
    //         */
    //         $existingCandidate = Candidate::query()
    //             ->where('organization_id', $batch->organization_id)
    //             ->where(function ($query) use ($email, $mobileNumber) {
    //                 $query->whereRaw('LOWER(email) = ?', [$email])
    //                     ->orWhere('mobile_number', $mobileNumber);
    //             })
    //             ->lockForUpdate()
    //             ->first();

    //         if ($existingCandidate) {
    //             $item->update([
    //                 'classification' => 'existing',
    //                 'parse_status' => 'existing',
    //                 'existing_candidate_id' => $existingCandidate->id,
    //                 'duplicate_item_id' => null,
    //                 'error_message' => 'Candidate already exists in ATS with the same email or mobile number.',
    //             ]);

    //             return;
    //         }

    //         $candidate = Candidate::create([
    //             'organization_id' => $batch->organization_id,
    //             'created_by' => $batch->created_by,
    //             'full_name' => $fullName,
    //             'email' => $email,
    //             'mobile_country_code' => $mobileCountryCode !== ''
    //                 ? $mobileCountryCode
    //                 : '+91',
    //             'mobile_number' => $mobileNumber,
    //             'current_location' => $candidateData['current_location'] ?? null,
    //             'notice_period' => $candidateData['notice_period'] ?? null,
    //             'gender' => $candidateData['gender'] ?? null,
    //             'date_of_birth' => $candidateData['date_of_birth'] ?? null,
    //             'linkedin_profile' => $candidateData['linkedin_profile'] ?? null,
    //             'current_ctc' => $candidateData['current_ctc'] ?? null,
    //             'current_ctc_currency' => $candidateData['current_ctc_currency'] ?? 'INR',
    //             'current_ctc_unit' => $candidateData['current_ctc_unit'] ?? 'LPA',
    //             'source' => $candidateData['source'] ?? 'Resume Import',
    //             'current_job_status' => $candidateData['current_job_status'] ?? null,
    //             'relocation_preference' => $candidateData['relocation_preference'] ?? null,
    //             'notes' => $candidateData['notes'] ?? null,
    //             'status' => $candidateData['status'] ?? 'active',
    //         ]);

    //         CandidateProfessionalDetail::create([
    //             'candidate_id' => $candidate->id,
    //             'current_job_title' => $professional['current_job_title'] ?? null,
    //             'current_company' => $professional['current_company'] ?? null,
    //             'total_experience' => $professional['total_experience'] ?? null,
    //             'relevant_experience' => $professional['relevant_experience'] ?? null,
    //             'highest_education' => $professional['highest_education'] ?? null,
    //             'expected_ctc' => $professional['expected_ctc'] ?? null,
    //             'expected_ctc_currency' => $professional['expected_ctc_currency'] ?? 'INR',
    //             'expected_ctc_unit' => $professional['expected_ctc_unit'] ?? 'LPA',
    //             'preferred_location' => $professional['preferred_location'] ?? null,
    //         ]);

    //         foreach (
    //             collect($parsed['skills'] ?? [])
    //                 ->filter(fn ($skill) => is_scalar($skill) && trim((string) $skill) !== '')
    //                 ->map(fn ($skill) => trim((string) $skill))
    //                 ->unique()
    //                 ->values()
    //             as $skill
    //         ) {
    //             CandidateSkill::create([
    //                 'candidate_id' => $candidate->id,
    //                 'skill_name' => $skill,
    //             ]);
    //         }

    //         foreach (
    //             collect($parsed['tags'] ?? [])
    //                 ->filter(fn ($tag) => is_scalar($tag) && trim((string) $tag) !== '')
    //                 ->map(fn ($tag) => trim((string) $tag))
    //                 ->unique()
    //                 ->values()
    //             as $tag
    //         ) {
    //             CandidateTag::create([
    //                 'candidate_id' => $candidate->id,
    //                 'tag_name' => $tag,
    //             ]);
    //         }

    //         $extension = strtolower((string) (
    //             $item->file_type
    //             ?: pathinfo($item->original_file_name, PATHINFO_EXTENSION)
    //         ));

    //         $finalPath = 'candidate-resumes/'
    //             . $batch->organization_id
    //             . '/'
    //             . $candidate->id
    //             . '/'
    //             . uniqid('resume_', true)
    //             . '.'
    //             . $extension;

    //         if (! Storage::disk('public')->exists($item->stored_file_path)) {
    //             throw new RuntimeException(
    //                 'Temporary resume file was not found during final save.'
    //             );
    //         }

    //         if (! Storage::disk('public')->move(
    //             $item->stored_file_path,
    //             $finalPath
    //         )) {
    //             throw new RuntimeException(
    //                 'Temporary resume file could not be moved during final save.'
    //             );
    //         }

    //         CandidateResume::create([
    //             'candidate_id' => $candidate->id,
    //             'file_name' => $item->original_file_name,
    //             'file_path' => $finalPath,
    //             'file_type' => $extension,
    //             'file_size' => $item->file_size,
    //             'is_ai_parsed' => true,
    //             'ai_parse_status' => 'parsed',
    //             'ai_confidence' => $item->accuracy_matched,
    //             'ai_summary' => $parsed['summary'] ?? null,
    //         ]);

    //         $item->update([
    //             'parse_status' => 'saved',
    //             'classification' => 'new',
    //             'saved_candidate_id' => $candidate->id,
    //             'existing_candidate_id' => null,
    //             'duplicate_item_id' => null,
    //             'saved_at' => now(),
    //             'error_message' => null,
    //             'stored_file_path' => $finalPath,
    //         ]);
    //     });
    // }

private function saveItem(
    ResumeImportBatch $batch,
    ResumeImportItem $item
): void {
    $parsed = $item->parsed_data ?? [];
    $candidateData = $parsed['candidate'] ?? [];
    $professional = $parsed['professional_details'] ?? [];

    $fullName = trim(
        (string) (
            $candidateData['full_name']
            ?? ''
        )
    );

    $email = strtolower(
        trim(
            (string) (
                $candidateData['email']
                ?? ''
            )
        )
    );

    $mobileCountryCode = trim(
        (string) (
            $candidateData['mobile_country_code']
            ?? '+91'
        )
    );

    $mobileNumber = $this->normalizeMobileNumber(
        $candidateData['mobile_number']
        ?? null
    );

    /*
    |--------------------------------------------------------------------------
    | Validation
    |--------------------------------------------------------------------------
    */

    if ($fullName === '') {
        throw new RuntimeException(
            'Required parsed field full_name is missing.'
        );
    }

    if (
        $email === ''
        ||
        filter_var(
            $email,
            FILTER_VALIDATE_EMAIL
        ) === false
    ) {
        throw new RuntimeException(
            'A valid candidate email is required.'
        );
    }

    if (
        ! preg_match(
            '/^[6-9][0-9]{9}$/',
            $mobileNumber
        )
    ) {
        throw new RuntimeException(
            'Candidate mobile number must be a valid 10 digit number.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | ATS Save
    |--------------------------------------------------------------------------
    */
    $additionalFields = [
    'date_of_birth',
    'highest_education',
    'variable_pay',
    'compensation_benefits',
    'other_benefits',
    'performance_ratings',
    'reason_for_job_change',
    'previous_experiences',
];

$additionalRules = array_filter(
    CandidateBulkFieldRules::rules(),
    static fn ($field) => in_array(
        explode('.', $field)[0],
        $additionalFields,
        true
    ),
    ARRAY_FILTER_USE_KEY
);

$validator = Validator::make(
    CandidateBulkFieldRules::flattened($parsed),
    $additionalRules,
    CandidateBulkFieldRules::messages()
);

if ($validator->fails()) {
    throw new RuntimeException(
        implode(' ', $validator->errors()->all())
    );
}

    DB::transaction(
        function () use (
            $batch,
            $item,
            $parsed,
            $candidateData,
            $professional,
            $fullName,
            $email,
            $mobileCountryCode,
            $mobileNumber
        ) {

            /*
            |--------------------------------------------------------------------------
            | Find Existing ATS Candidate
            |--------------------------------------------------------------------------
            |
            | Same email OR same mobile:
            |
            | existing -> update
            | not found -> create
            |--------------------------------------------------------------------------
            */

            $candidate = Candidate::query()
                ->where(
                    'organization_id',
                    $batch->organization_id
                )
                ->where(
                    function ($query) use (
                        $email,
                        $mobileNumber
                    ) {
                        $query
                            ->whereRaw(
                                'LOWER(email) = ?',
                                [$email]
                            )
                            ->orWhere(
                                'mobile_number',
                                $mobileNumber
                            );
                    }
                )
                ->lockForUpdate()
                ->first();

            $candidateWasExisting =
                $candidate !== null;

            /*
            |--------------------------------------------------------------------------
            | Existing Candidate -> Update
            |--------------------------------------------------------------------------
            */

            if ($candidate) {

                $candidateUpdateData = [
                    'full_name' =>
                        $fullName,

                    'email' =>
                        $email,

                    'mobile_country_code' =>
                        $mobileCountryCode !== ''
                            ? $mobileCountryCode
                            : '+91',

                    'mobile_number' =>
                        $mobileNumber,

                    'current_location' =>
                        $candidateData['current_location']
                        ?? null,

                    'notice_period' =>
                        $candidateData['notice_period']
                        ?? null,

                    'gender' =>
                        $candidateData['gender']
                        ?? null,

                    'date_of_birth' =>
                        $candidateData['date_of_birth']
                        ?? null,

                    'linkedin_profile' =>
                        $candidateData['linkedin_profile']
                        ?? null,

                    'current_ctc' =>
                        $candidateData['current_ctc']
                        ?? null,

                    'current_ctc_currency' =>
                        $candidateData['current_ctc_currency']
                        ?? null,

                    'current_ctc_unit' =>
                        $candidateData['current_ctc_unit']
                        ?? null,

                    'current_job_status' =>
                        $candidateData['current_job_status']
                        ?? null,

                    'relocation_preference' =>
                        $candidateData['relocation_preference']
                        ?? null,

                    'notes' =>
                        $candidateData['notes']
                        ?? null,
                ];

                /*
                |--------------------------------------------------------------------------
                | Do Not Clear Old Data When New Resume Has Empty Value
                |--------------------------------------------------------------------------
                */

                $candidateUpdateData = array_filter(
                    $candidateUpdateData,
                    static fn ($value) =>
                        $value !== null
                        &&
                        $value !== ''
                );

                $candidate->update(
                    $candidateUpdateData
                );

            } else {

                /*
                |--------------------------------------------------------------------------
                | New Candidate
                |--------------------------------------------------------------------------
                */

                $candidate = Candidate::create([
                    'organization_id' =>
                        $batch->organization_id,

                    'created_by' =>
                        $batch->created_by,

                    'full_name' =>
                        $fullName,

                    'email' =>
                        $email,

                    'mobile_country_code' =>
                        $mobileCountryCode !== ''
                            ? $mobileCountryCode
                            : '+91',

                    'mobile_number' =>
                        $mobileNumber,

                    'current_location' =>
                        $candidateData['current_location']
                        ?? null,

                    'notice_period' =>
                        $candidateData['notice_period']
                        ?? null,

                    'gender' =>
                        $candidateData['gender']
                        ?? null,

                    'date_of_birth' =>
                        $candidateData['date_of_birth']
                        ?? null,

                    'linkedin_profile' =>
                        $candidateData['linkedin_profile']
                        ?? null,

                    'current_ctc' =>
                        $candidateData['current_ctc']
                        ?? null,

                    'current_ctc_currency' =>
                        $candidateData['current_ctc_currency']
                        ?? 'INR',

                    'current_ctc_unit' =>
                        $candidateData['current_ctc_unit']
                        ?? 'LPA',

                    'source' =>
                        $candidateData['source']
                        ?? 'Resume Import',

                    'current_job_status' =>
                        $candidateData['current_job_status']
                        ?? null,

                    'relocation_preference' =>
                        $candidateData['relocation_preference']
                        ?? null,

                    'notes' =>
                        $candidateData['notes']
                        ?? null,

                    'status' =>
                        $candidateData['status']
                        ?? 'active',
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Professional Details
            |--------------------------------------------------------------------------
            */

            $professionalData = [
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

                'expected_ctc_currency' =>
                    $professional['expected_ctc_currency']
                    ?? null,

                'expected_ctc_unit' =>
                    $professional['expected_ctc_unit']
                    ?? null,

                'preferred_location' =>
                    $professional['preferred_location']
                    ?? null,
            ];

            /*
            |--------------------------------------------------------------------------
            | Existing Candidate - Don't Clear Old Professional Data
            |--------------------------------------------------------------------------
            */

            if ($candidateWasExisting) {

                $professionalData = array_filter(
                    $professionalData,
                    static fn ($value) =>
                        $value !== null
                        &&
                        $value !== ''
                );

            } else {

                if (
                    empty(
                        $professionalData[
                            'expected_ctc_currency'
                        ]
                    )
                ) {
                    $professionalData[
                        'expected_ctc_currency'
                    ] = 'INR';
                }

                if (
                    empty(
                        $professionalData[
                            'expected_ctc_unit'
                        ]
                    )
                ) {
                    $professionalData[
                        'expected_ctc_unit'
                    ] = 'LPA';
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Professional Details Create / Update
            |--------------------------------------------------------------------------
            */
            foreach ([
    'variable_pay',
    'compensation_benefits',
    'other_benefits',
    'performance_ratings',
    'reason_for_job_change',
] as $field) {

    if (! array_key_exists($field, $professional)) {
        continue;
    }

    $value = $professional[$field];

    if (
        $candidateWasExisting
        && (
            $value === null
            || $value === ''
            || $value === []
        )
    ) {
        continue;
    }

    $professionalData[$field] = $value;
}

            if (
                ! $candidateWasExisting
                ||
                $professionalData !== []
            ) {
                CandidateProfessionalDetail::updateOrCreate(
                    [
                        'candidate_id' =>
                            $candidate->id,
                    ],
                    $professionalData
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Skills
            |--------------------------------------------------------------------------
            */
            /*
|--------------------------------------------------------------------------
| Previous Experiences Create / Update
|--------------------------------------------------------------------------
*/

if (! empty($parsed['previous_experiences'])) {

    $candidate->previousExperiences()->delete();

    foreach ($parsed['previous_experiences'] as $previous) {

        $experience = $previous['experience'] ?? null;

        if (isset($previous['experience_year'])) {

            $experience = round(
                (int) $previous['experience_year']
                + (int) ($previous['experience_month'] ?? 0) / 12,
                2
            );

        } elseif (
            isset($previous['experience_month'])
            && (
                $experience === null
                || floor((float) $experience) === (float) $experience
            )
        ) {

            $experience = round(
                (float) $experience
                + (int) $previous['experience_month'] / 12,
                2
            );
        }

        $candidate->previousExperiences()->create([
            'company_name' => $previous['company_name'],
            'job_title' => $previous['job_title'],
            'experience' => $experience,
        ]);
    }
}

            $skills = collect(
                $parsed['skills']
                ?? []
            )
                ->filter(
                    fn ($skill) =>
                        is_scalar($skill)
                        &&
                        trim(
                            (string) $skill
                        ) !== ''
                )
                ->map(
                    fn ($skill) =>
                        trim(
                            (string) $skill
                        )
                )
                ->unique()
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Replace Skills Only If New Resume Has Skills
            |--------------------------------------------------------------------------
            */

            if ($skills->isNotEmpty()) {

                CandidateSkill::query()
                    ->where(
                        'candidate_id',
                        $candidate->id
                    )
                    ->delete();

                $now = now();

                $skillRows = $skills
                    ->map(
                        fn ($skill) => [
                            'candidate_id' =>
                                $candidate->id,

                            'skill_name' =>
                                $skill,

                            'created_at' =>
                                $now,

                            'updated_at' =>
                                $now,
                        ]
                    )
                    ->values()
                    ->all();

                if ($skillRows !== []) {
                    CandidateSkill::insert(
                        $skillRows
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Tags
            |--------------------------------------------------------------------------
            */

            $tags = collect(
                $parsed['tags']
                ?? []
            )
                ->filter(
                    fn ($tag) =>
                        is_scalar($tag)
                        &&
                        trim(
                            (string) $tag
                        ) !== ''
                )
                ->map(
                    fn ($tag) =>
                        trim(
                            (string) $tag
                        )
                )
                ->unique()
                ->values();

            /*
            |--------------------------------------------------------------------------
            | Replace Tags Only If New Resume Has Tags
            |--------------------------------------------------------------------------
            */

            if ($tags->isNotEmpty()) {

                CandidateTag::query()
                    ->where(
                        'candidate_id',
                        $candidate->id
                    )
                    ->delete();

                $now = now();

                $tagRows = $tags
                    ->map(
                        fn ($tag) => [
                            'candidate_id' =>
                                $candidate->id,

                            'tag_name' =>
                                $tag,

                            'created_at' =>
                                $now,

                            'updated_at' =>
                                $now,
                        ]
                    )
                    ->values()
                    ->all();

                if ($tagRows !== []) {
                    CandidateTag::insert(
                        $tagRows
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Resume Extension
            |--------------------------------------------------------------------------
            */

            $extension = strtolower(
                (string) (
                    $item->file_type
                    ?:
                    pathinfo(
                        $item->original_file_name,
                        PATHINFO_EXTENSION
                    )
                )
            );

            /*
            |--------------------------------------------------------------------------
            | Permanent ATS Resume Storage Path
            |--------------------------------------------------------------------------
            |
            | Physical file/storage operations ke liye relative path.
            |--------------------------------------------------------------------------
            */

            $finalPath =
                'candidate-resumes/'
                . $batch->organization_id
                . '/'
                . $candidate->id
                . '/'
                . uniqid(
                    'resume_',
                    true
                )
                . '.'
                . $extension;

            /*
            |--------------------------------------------------------------------------
            | Temporary Resume Must Exist
            |--------------------------------------------------------------------------
            */

            if (
                ! Storage::disk('public')
                    ->exists(
                        $item->stored_file_path
                    )
            ) {
                throw new RuntimeException(
                    'Temporary resume file was not found during final save.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Move Temp Resume To Permanent ATS Storage
            |--------------------------------------------------------------------------
            */

            if (
                ! Storage::disk('public')
                    ->move(
                        $item->stored_file_path,
                        $finalPath
                    )
            ) {
                throw new RuntimeException(
                    'Temporary resume file could not be moved during final save.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | FULL Resume URL For ats_candidate_resumes.file_path
            |--------------------------------------------------------------------------
            |
            | Example:
            |
            | https://ats.workassist.tech/storage/candidate-resumes/1/100/resume.pdf
            |--------------------------------------------------------------------------
            */

            $storageUrl = Storage::disk('public')
                ->url(
                    $finalPath
                );

            /*
            |--------------------------------------------------------------------------
            | Storage::url Can Return:
            |
            | /storage/...
            | OR
            | http(s)://domain/storage/...
            |
            | Dono handle karte hain.
            |--------------------------------------------------------------------------
            */

            if (
                str_starts_with(
                    $storageUrl,
                    'http://'
                )
                ||
                str_starts_with(
                    $storageUrl,
                    'https://'
                )
            ) {
                $fullResumeUrl =
                    $storageUrl;
            } else {
                $fullResumeUrl =
                    rtrim(
                        config('app.url'),
                        '/'
                    )
                    . '/'
                    . ltrim(
                        $storageUrl,
                        '/'
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Existing Candidate Resume
            |--------------------------------------------------------------------------
            */

            $candidateResume = CandidateResume::query()
                ->where(
                    'candidate_id',
                    $candidate->id
                )
                ->latest('id')
                ->first();

            /*
            |--------------------------------------------------------------------------
            | Existing Resume -> Update
            |--------------------------------------------------------------------------
            */

            if ($candidateResume) {

                /*
                |--------------------------------------------------------------------------
                | Existing DB Value Can Be:
                |
                | OLD:
                | candidate-resumes/1/100/resume.pdf
                |
                | NEW:
                | https://ats.workassist.tech/storage/candidate-resumes/...
                |--------------------------------------------------------------------------
                */

                $oldResumeValue =
                    trim(
                        (string) (
                            $candidateResume->file_path
                            ?? ''
                        )
                    );

                $oldResumePath =
                    null;

                if ($oldResumeValue !== '') {

                    /*
                    |--------------------------------------------------------------------------
                    | Full URL -> Extract Storage Relative Path
                    |--------------------------------------------------------------------------
                    */

                    if (
                        str_starts_with(
                            $oldResumeValue,
                            'http://'
                        )
                        ||
                        str_starts_with(
                            $oldResumeValue,
                            'https://'
                        )
                    ) {

                        $oldUrlPath =
                            parse_url(
                                $oldResumeValue,
                                PHP_URL_PATH
                            );

                        if (
                            is_string(
                                $oldUrlPath
                            )
                            &&
                            $oldUrlPath !== ''
                        ) {

                            /*
                            |--------------------------------------------------------------------------
                            | /storage/candidate-resumes/... ->
                            | candidate-resumes/...
                            |--------------------------------------------------------------------------
                            */

                            if (
                                str_starts_with(
                                    $oldUrlPath,
                                    '/storage/'
                                )
                            ) {
                                $oldResumePath =
                                    substr(
                                        $oldUrlPath,
                                        strlen(
                                            '/storage/'
                                        )
                                    );

                            } else {

                                $oldResumePath =
                                    ltrim(
                                        $oldUrlPath,
                                        '/'
                                    );
                            }
                        }

                    } else {

                        /*
                        |--------------------------------------------------------------------------
                        | Backward Compatibility For Existing Relative Paths
                        |--------------------------------------------------------------------------
                        */

                        $oldResumePath =
                            ltrim(
                                $oldResumeValue,
                                '/'
                            );

                        /*
                        |--------------------------------------------------------------------------
                        | If Old DB Value Was storage/candidate-resumes/...
                        |--------------------------------------------------------------------------
                        */

                        if (
                            str_starts_with(
                                $oldResumePath,
                                'storage/'
                            )
                        ) {
                            $oldResumePath =
                                substr(
                                    $oldResumePath,
                                    strlen(
                                        'storage/'
                                    )
                                );
                        }
                    }
                }

                /*
                |--------------------------------------------------------------------------
                | Update Candidate Resume With FULL URL
                |--------------------------------------------------------------------------
                */

                $candidateResume->update([
                    'file_name' =>
                        $item->original_file_name,

                    /*
                    |--------------------------------------------------------------------------
                    | Full URL Stored In DB
                    |--------------------------------------------------------------------------
                    */

                    'file_path' =>
                        $fullResumeUrl,

                    'file_type' =>
                        $extension,

                    'file_size' =>
                        $item->file_size,

                    'is_ai_parsed' =>
                        true,

                    'ai_parse_status' =>
                        'parsed',

                    'ai_confidence' =>
                        $item->accuracy_matched,

                    'ai_summary' =>
                        $parsed['summary']
                        ?? null,
                ]);

                /*
                |--------------------------------------------------------------------------
                | Delete Old Physical Resume
                |--------------------------------------------------------------------------
                */

                if (
                    ! empty(
                        $oldResumePath
                    )
                    &&
                    $oldResumePath !==
                        $finalPath
                    &&
                    Storage::disk(
                        'public'
                    )->exists(
                        $oldResumePath
                    )
                ) {
                    Storage::disk(
                        'public'
                    )->delete(
                        $oldResumePath
                    );
                }

            } else {

                /*
                |--------------------------------------------------------------------------
                | First Resume -> Create
                |--------------------------------------------------------------------------
                */

                CandidateResume::create([
                    'candidate_id' =>
                        $candidate->id,

                    'file_name' =>
                        $item->original_file_name,

                    /*
                    |--------------------------------------------------------------------------
                    | Full URL Stored In DB
                    |--------------------------------------------------------------------------
                    */

                    'file_path' =>
                        $fullResumeUrl,

                    'file_type' =>
                        $extension,

                    'file_size' =>
                        $item->file_size,

                    'is_ai_parsed' =>
                        true,

                    'ai_parse_status' =>
                        'parsed',

                    'ai_confidence' =>
                        $item->accuracy_matched,

                    'ai_summary' =>
                        $parsed['summary']
                        ?? null,
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Mark Import Item Saved
            |--------------------------------------------------------------------------
            |
            | IMPORTANT:
            | stored_file_path full URL nahi hoga.
            |
            | Internal storage operations ke liye relative path hi rahega.
            |--------------------------------------------------------------------------
            */

            $item->update([
                'parse_status' =>
                    'saved',

                'classification' =>
                    'new',

                'saved_candidate_id' =>
                    $candidate->id,

                'existing_candidate_id' =>
                    $candidateWasExisting
                        ? $candidate->id
                        : null,

                'duplicate_item_id' =>
                    null,

                'saved_at' =>
                    now(),

                'error_message' =>
                    null,

                /*
                |--------------------------------------------------------------------------
                | Relative Path Intentionally
                |--------------------------------------------------------------------------
                */

                'stored_file_path' =>
                    $finalPath,
            ]);
        }
    );
}


    private function deleteUnimportedItems(int $batchId): void
    {
        ResumeImportItem::query()
            ->where('batch_id', $batchId)
            ->where('parse_status', '!=', 'saved')
            ->orderBy('id')
            ->chunkById(250, function ($items) {
                foreach ($items as $item) {
                    if (
                        ! empty($item->stored_file_path)
                        && Storage::disk('public')->exists($item->stored_file_path)
                    ) {
                        Storage::disk('public')->delete($item->stored_file_path);
                    }

                    if (method_exists($item, 'forceDelete')) {
                        $item->forceDelete();
                    } else {
                        $item->delete();
                    }
                }
            });
    }

    private function refreshBatch(int $batchId, bool $finished): void
    {
        $batch = ResumeImportBatch::query()->find($batchId);

        if (! $batch) {
            return;
        }

        $itemsQuery = ResumeImportItem::query()
            ->where('batch_id', $batchId);

        $totalItems = (clone $itemsQuery)->count();
        $savedItems = (clone $itemsQuery)
            ->where('parse_status', 'saved')
            ->count();

        $batch->update([
            'status' => $finished ? 'completed' : 'saving',
            'total_resumes' => $totalItems,
            'processed_resumes' => $totalItems,
            'saved_resumes' => $savedItems,
            'ready_resumes' => 0,
            'error_resumes' => 0,
            'existing_resumes' => 0,
            'duplicate_resumes' => 0,
            'skipped_resumes' => 0,
            'save_completed_at' => $finished ? now() : null,
            'failure_message' => null,
        ]);
    }

    private function normalizeMobileNumber(mixed $mobileNumber): string
    {
        $mobileNumber = preg_replace(
            '/\D+/',
            '',
            (string) $mobileNumber
        );

        if (! is_string($mobileNumber)) {
            return '';
        }

        if (
            strlen($mobileNumber) === 12
            && str_starts_with($mobileNumber, '91')
        ) {
            return substr($mobileNumber, 2);
        }

        return $mobileNumber;
    }

    public function failed(Throwable $exception): void
    {
        ResumeImportBatch::query()
            ->whereKey($this->batchId)
            ->update([
                'status' => 'failed',
                'failure_message' => $exception->getMessage(),
                'save_completed_at' => now(),
            ]);

        Log::error('Bulk resume batch save job failed.', [
            'batch_id' => $this->batchId,
            'message' => $exception->getMessage(),
            'line' => $exception->getLine(),
            'file' => $exception->getFile(),
        ]);
    }
}