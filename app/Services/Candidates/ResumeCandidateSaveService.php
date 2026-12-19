<?php



namespace App\Services\Candidates;



use App\Models\Candidates\Candidate;
use Illuminate\Support\Facades\Log;

use App\Models\Candidates\CandidateProfessionalDetail;

use App\Models\Candidates\CandidateResume;

use App\Models\Candidates\CandidateSkill;

use App\Models\Candidates\CandidateTag;

use App\Models\Candidates\ResumeImportBatch;

use App\Models\Candidates\ResumeImportItem;

use Illuminate\Support\Facades\DB;

use Illuminate\Support\Facades\Storage;

use RuntimeException;



/**

* Same candidate save business logic extracted from the existing batch job so

* multiple queue workers can execute it in parallel.

*/

class ResumeCandidateSaveService

{

    public function save(

        ResumeImportBatch $batch,

        ResumeImportItem $item

    ): void {
        // Resume is mandatory for bulk candidate creation and update.
$resumePath = trim((string) $item->stored_file_path);

if ($resumePath === '') {
    throw new RuntimeException(
        'Resume is required.'
    );
}

if (! Storage::disk('public')->exists($resumePath)) {
    throw new RuntimeException(
        'Resume file not found in storage.'
    );
}

$extension = strtolower(
    pathinfo(
        (string) $item->original_file_name,
        PATHINFO_EXTENSION
    )
);

if (! in_array($extension, ['pdf', 'doc', 'docx'], true)) {
    throw new RuntimeException(
        'Resume must be a PDF, DOC or DOCX file.'
    );
}

$fileSize = Storage::disk('public')->size($resumePath);

if ($fileSize <= 0) {
    throw new RuntimeException(
        'Resume file is empty.'
    );
}

if ($fileSize > 5120 * 1024) {
    throw new RuntimeException(
        'Resume file size must not exceed 5 MB.'
    );
}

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

       | Validation: exactly CandidateController field constraints

       |--------------------------------------------------------------------------

       */

        $errors = CandidateBulkFieldRules::errors($parsed);

        if ($errors !== []) {

            throw new RuntimeException(

                'Required or invalid candidate fields: '

                . collect($errors)->flatten()->implode(' ')

            );

        }



        /*

       |--------------------------------------------------------------------------

       | ATS Save

       |--------------------------------------------------------------------------

       */



        // try {
        //     $workassistCheck = \Illuminate\Support\Facades\Http::withHeaders([
        //         'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
        //         'Accept' => 'application/json',
        //     ])->connectTimeout(5)->timeout(10)->post(
        //         rtrim((string) env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/candidate-check',
        //         ['email' => $email, 'mobile_number' => $mobileNumber]
        //     );
        // } catch (\Exception $e) {
        //     throw new \RuntimeException('Unable to verify candidate on Workassist. Please try again.');
        // }

        // $workassistExists = $workassistCheck->status() === 409
        //     && data_get($workassistCheck->json(), 'data.exists') === true;

        // if (! $workassistExists && ($workassistCheck->status() !== 200
        //     || data_get($workassistCheck->json(), 'data.exists') !== false
        //     || data_get($workassistCheck->json(), 'data.can_create_candidate') !== true)) {
        //     throw new \RuntimeException('Unable to verify candidate on Workassist. Please try again.');
        // }

        // if ($workassistExists) {
        //     throw new RuntimeException('This candidate already exists on Workassist.');
        // }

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



                $importUser = null;
$before = [];

if ($candidate) {
    $importUser = \App\Models\User::find($batch->created_by);

    if (! $importUser) {
        throw new RuntimeException(
            'Resume import user was not found.'
        );
    }

    $before = $this->candidateOwnershipAuditSnapshot($candidate);
}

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



                // Normalize split experience using the existing decimal-years format.
                foreach (['total_experience', 'relevant_experience'] as $field) {
                    $year = $professional[$field . '_year'] ?? null;
                    $month = $professional[$field . '_month'] ?? null;
                    $decimal = $professional[$field] ?? null;
                    if ($year !== null && $year !== '') {
                        $professional[$field] = round((int) $year + (int) $month / 12, 2);
                    } elseif ($month !== null && $month !== '' && ($decimal === null || $decimal === '' || floor((float) $decimal) === (float) $decimal)) {
                        $professional[$field] = round((float) $decimal + (int) $month / 12, 2);
                    }
                }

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



                    /*

                   |--------------------------------------------------------------------------

                   | Do Not Invent CTC Metadata

                   |--------------------------------------------------------------------------

                   |

                   | Currency/unit are stored only when expected_ctc itself exists.

                   |--------------------------------------------------------------------------

                   */



                    if (

                        empty(

                            $professionalData[

                                'expected_ctc'

                            ]

                        )

                    ) {

                        $professionalData[

                            'expected_ctc_currency'

                        ] = null;



                        $professionalData[

                            'expected_ctc_unit'

                        ] = null;

                    } else {

                        $professionalData[

                            'expected_ctc_currency'

                        ] = ! empty(

                            $professionalData[

                                'expected_ctc_currency'

                            ]

                        )

                            ? $professionalData[

                                'expected_ctc_currency'

                            ]

                            : 'INR';



                        $professionalData[

                            'expected_ctc_unit'

                        ] = ! empty(

                            $professionalData[

                                'expected_ctc_unit'

                            ]

                        )

                            ? $professionalData[

                                'expected_ctc_unit'

                            ]

                            : 'LPA';

                    }

                }



                /*

               |--------------------------------------------------------------------------

               | Professional Details Create / Update

               |--------------------------------------------------------------------------

               */



                // Preserve existing values when the parser supplies no new data.
                foreach (['variable_pay', 'compensation_benefits', 'other_benefits', 'performance_ratings', 'reason_for_job_change'] as $field) {
                    if (! array_key_exists($field, $professional)) {
                        continue;
                    }
                    $value = $professional[$field];
                    if ($candidateWasExisting && ($value === null || $value === '' || $value === [])) {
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



                // Replace previous experiences only when new history is available.
                if (! empty($parsed['previous_experiences'])) {
                    $candidate->previousExperiences()->delete();

                    foreach ($parsed['previous_experiences'] as $previous) {
                        $experience = $previous['experience'] ?? null;
                        if (isset($previous['experience_year']) || isset($previous['experience_month'])) {
                            $experience = round((int) ($previous['experience_year'] ?? 0) + (int) ($previous['experience_month'] ?? 0) / 12, 2);
                        }

                        $candidate->previousExperiences()->create([
                            'company_name' => $previous['company_name'],
                            'job_title' => $previous['job_title'],
                            'experience' => $experience,
                        ]);
                    }
                }

                /*

               |--------------------------------------------------------------------------

               | Skills

               |--------------------------------------------------------------------------

               */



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
    pathinfo(
        (string) $item->original_file_name,
        PATHINFO_EXTENSION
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

                       ->copy(
    $item->stored_file_path,
    $finalPath
)

                ) {

                   throw new RuntimeException(
    'Temporary resume file could not be copied during final save.'
);

                }



                /*

               |--------------------------------------------------------------------------

               | FULL Resume URL For ats_candidate_resumes.file_path

               |--------------------------------------------------------------------------

               |

               | Example:

               |

               | https\://ats.workassist.tech/storage/candidate-resumes/1/100/resume.pdf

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

                        'http\://'

                    )

                    ||

                    str_starts_with(

                        $storageUrl,

                        'https\://'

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

              /*
|--------------------------------------------------------------------------
| Replace Candidate Resume
|--------------------------------------------------------------------------
*/

// Collect all old resumes of the current candidate only.
$oldResumePaths = CandidateResume::query()
    ->where('candidate_id', $candidate->id)
    ->pluck('file_path');

// Delete old DB records inside the transaction.
CandidateResume::query()
    ->where('candidate_id', $candidate->id)
    ->delete();

// Create one new resume record.
CandidateResume::create([
    'candidate_id' => $candidate->id,
    'file_name' => $item->original_file_name,
    'file_path' => $fullResumeUrl,
    'file_type' => $extension,
    'file_size' => Storage::disk('public')->size($finalPath),
    'is_ai_parsed' => true,
    'ai_parse_status' => 'parsed',
    'ai_confidence' => $item->accuracy_matched,
    'ai_summary' => $parsed['summary'] ?? null,
]);

$directory = 'candidate-resumes/'
    . $batch->organization_id
    . '/'
    . $candidate->id;

$temporaryResumePath = (string) $item->stored_file_path;
$candidateId = $candidate->id;

// Physical file cleanup only after successful DB commit.
DB::afterCommit(function () use (
    $oldResumePaths,
    $directory,
    $finalPath,
    $temporaryResumePath,
    $candidateId
) {
    foreach ($oldResumePaths->unique() as $oldFilePath) {
        try {
            $oldFilePath = trim((string) $oldFilePath);

            if ($oldFilePath === '') {
                continue;
            }

            $oldPath = parse_url(
                $oldFilePath,
                PHP_URL_PATH
            );

            if (! is_string($oldPath)) {
                continue;
            }

            $oldPath = ltrim(
                rawurldecode($oldPath),
                '/'
            );

            if (str_starts_with($oldPath, 'storage/')) {
                $oldPath = substr(
                    $oldPath,
                    strlen('storage/')
                );
            }

            // Only current candidate's resume directory.
            if (! str_starts_with(
                $oldPath,
                $directory . '/'
            )) {
                continue;
            }

            $oldFileName = substr(
                $oldPath,
                strlen($directory . '/')
            );

            // Prevent invalid or nested file paths.
            if (
                $oldFileName === ''
                || $oldFileName === '.'
                || $oldFileName === '..'
                || str_contains($oldFileName, '/')
                || str_contains($oldFileName, '\\')
                || str_contains($oldFileName, "\0")
            ) {
                continue;
            }

            // Never delete the new resume.
            if ($oldPath === $finalPath) {
                continue;
            }

            // Never delete a file referenced by another resume.
            $stillReferenced = CandidateResume::query()
                ->where(
                    'file_path',
                    'like',
                    '%' . $oldFileName . '%'
                )
                ->exists();

            if ($stillReferenced) {
                continue;
            }

            if (Storage::disk('public')->exists($oldPath)) {
                if (! Storage::disk('public')->delete($oldPath)) {
                    Log::warning(
                        'Old bulk candidate resume deletion failed.',
                        [
                            'candidate_id' => $candidateId,
                            'file_path' => $oldPath,
                        ]
                    );
                }
            }

        } catch (\Throwable $e) {
            Log::warning(
                'Old bulk candidate resume could not be deleted.',
                [
                    'candidate_id' => $candidateId,
                    'file_path' => $oldFilePath,
                    'message' => $e->getMessage(),
                ]
            );
        }
    }

    // Remove temporary import file only after successful commit.
    try {
        if (
            $temporaryResumePath !== ''
            && $temporaryResumePath !== $finalPath
            && ! str_starts_with(
                ltrim($temporaryResumePath, '/'),
                'candidate-resumes/'
            )
            && Storage::disk('public')->exists($temporaryResumePath)
        ) {
            $temporaryFileStillReferenced = ResumeImportItem::query()
                ->where('stored_file_path', $temporaryResumePath)
                ->exists();

            if (! $temporaryFileStillReferenced) {
                if (! Storage::disk('public')->delete(
                    $temporaryResumePath
                )) {
                    Log::warning(
                        'Temporary bulk resume deletion failed.',
                        [
                            'candidate_id' => $candidateId,
                            'file_path' => $temporaryResumePath,
                        ]
                    );
                }
            }
        }
    } catch (\Throwable $e) {
        Log::warning(
            'Temporary bulk resume cleanup failed.',
            [
                'candidate_id' => $candidateId,
                'file_path' => $temporaryResumePath,
                'message' => $e->getMessage(),
            ]
        );
    }
});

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



                if ($candidateWasExisting) {
                    $after = $this->candidateOwnershipAuditSnapshot($candidate);
                    $changes = [];
                    foreach ($after as $section => $value) {
                        if ($before[$section] !== $value) {
                            $changes[$section] = ['old' => $before[$section], 'new' => $value];
                        }
                    }
                    \App\Services\AuditLogService::log('candidates', 'candidate', (int) $candidate->id, 'updated', $importUser, [
                        'created_by' => $candidate->created_by,
                        'source' => 'bulk_resume_upload',
                        'changed_fields' => $changes,
                    ], (int) $candidate->organization_id);
                }

                $item->update([

                    'parse_status' =>

                        'saved',



                    'classification' =>

                        $candidateWasExisting ? 'existing' : 'new',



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

                        '',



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

    private function candidateOwnershipAuditSnapshot(Candidate $candidate): array
    {
        $candidate = $candidate->fresh()->load(['professionalDetail', 'skills', 'tags', 'resumes', 'previousExperiences']);
        return [
            'candidate' => $candidate->getAttributes(),
            'professional_details' => $candidate->professionalDetail?->getAttributes(),
            'previous_experiences' => $candidate->previousExperiences->map(fn ($previous) => $previous->only(['company_name', 'job_title', 'experience']))->sortBy(fn ($previous) => json_encode($previous))->values()->all(),
            'skills' => $candidate->skills->pluck('skill_name')->sort()->values()->all(),
            'tags' => $candidate->tags->pluck('tag_name')->sort()->values()->all(),
            'resume_ids' => $candidate->resumes->pluck('id')->sort()->values()->all(),
            'resumes' => $candidate->resumes->sortBy('id')->map(fn ($resume) => $resume->getAttributes())->values()->all(),
        ];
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



}