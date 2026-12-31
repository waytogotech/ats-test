<?php

namespace App\Services\Candidates;

use App\Models\Approval\AtsEmailPrefillRequestItem;
use App\Models\Candidates\AtsCandidateJobTracker;
use App\Models\Candidates\Candidate;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Candidates\CandidateProfessionalDetail;
use App\Models\Candidates\CandidateSkill;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;
use App\Models\Job\JobBasicDetail;
use App\Models\User;
use App\Services\Approval\BulkEmailApprovalTrackerService;
use App\Services\AuditLogService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CandidateJobTrackerService
{
    // Only candidate-level fields can be reused across jobs.
    private const WORKASSIST_COMMON_FIELDS = [
        'full_name', 'email', 'mobile_number', 'gender', 'date_of_birth',
        'current_company', 'current_job_title', 'current_ctc',
        'total_experience', 'highest_education', 'skills',
        'current_location', 'notice_period',
    ];

    /*
    |--------------------------------------------------------------------------
    | Preview Candidate Tracker
    |--------------------------------------------------------------------------
    */

    public function preview(
        JobBasicDetail $job,
        User $actor,
        array $identity
    ): array {
        $state = $this->prepare(
            $job,
            $actor,
            $identity
        );

        return $state['response'];
    }

    /*
    |--------------------------------------------------------------------------
    | Save Or Update Manual Tracker Values
    |--------------------------------------------------------------------------
    */

    public function save(
        JobBasicDetail $job,
        User $actor,
        array $identity,
        array $manualValues = [],
        array $trackerValues = []
    ): array {
        return $this->persist(
            $job,
            $actor,
            $identity,
            $manualValues,
            false,
            $trackerValues
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Before Sending CV Approval
    |--------------------------------------------------------------------------
    */

    public function validateForApproval(
        JobBasicDetail $job,
        User $actor,
        array $identity
    ): array {
        return $this->persist(
            $job,
            $actor,
            $identity,
            [],
            true
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Persist Candidate Job Tracker
    |--------------------------------------------------------------------------
    */

    private function persist(
        JobBasicDetail $job,
        User $actor,
        array $identity,
        array $manualValues,
        bool $requireComplete,
        array $trackerValues = []
    ): array {
        return DB::transaction(function () use (
            $job,
            $actor,
            $identity,
            $manualValues,
            $requireComplete,
            $trackerValues
        ) {

            // Serialize tracker writes for the same job.
            $lockedJob = JobBasicDetail::query()
                ->whereKey($job->id)
                ->lockForUpdate()
                ->firstOrFail();

            /*
             |--------------------------------------------------------------------------
             | Update Candidate System Tracker Fields
             |--------------------------------------------------------------------------
             */

            $isWorkassist =
                ($identity['candidate_source'] ?? null) === 'workassist_candidate';

            // ATS profile updates must never run for a Workassist candidate.
            if (! $isWorkassist && ! empty($trackerValues)) {

                $normalizedIdentity = $this->normalizeIdentity(
                    $lockedJob,
                    $actor,
                    $identity
                );

                $lockedJob->load('companyDetail.company');

                $company = $lockedJob->companyDetail?->company;

                if (! $company) {
                    throw ValidationException::withMessages([
                        'company_id' => [
                            'Company details are not configured for this job.',
                        ],
                    ]);
                }

                $this->updateCandidateProfile(
                    $normalizedIdentity,
                    $actor,
                    $company->tracker_fields ?? [],
                    $trackerValues
                );
            }

            $state = $this->prepare(
                $lockedJob,
                $actor,
                $identity,
                $manualValues,
                true,
                $isWorkassist ? $trackerValues : [],
                $isWorkassist && ! $requireComplete,
                $isWorkassist && $requireComplete
            );

            $response = $state['response'];

            if (
                $requireComplete
                && ! $response['can_submit']
            ) {
                $this->throwMissingFields($response);
            }

            // Workassist approvals require a complete, previously saved tracker.
            // Never implicitly save prefills during an approval request.
            if ($isWorkassist && $requireComplete) {
                return $response;
            }

            $record = $state['record']
                ?? new AtsCandidateJobTracker;

            $trackerValuesToSave = $response['tracker_values'];
            $manualValuesToSave = $response['manual_values'];

            // Keep email-selected fields outside the current CV configuration.
            if (
                $isWorkassist
                && $record->exists
                && (int) $record->company_id === (int) $response['company_id']
            ) {
                $trackerValuesToSave = array_replace(
                    $record->tracker_values ?? [],
                    $trackerValuesToSave
                );

                $manualValuesToSave = array_replace(
                    $record->manual_values ?? [],
                    $manualValuesToSave
                );
            }

            $record->fill(array_merge(
                $state['identity'],
                [
                    'company_id' => $response['company_id'],

                    'tracker_values' => $trackerValuesToSave,

                    'manual_values' => $manualValuesToSave ?: null,

                    'updated_by' => $actor->id,
                ]
            ));

            if (! $record->exists) {
                $record->created_by = $actor->id;
            }

            $saved = $record->save();

            if ($isWorkassist && ! $saved) {
                throw ValidationException::withMessages([
                    'tracker_fields' => [
                        'Unable to save the Workassist candidate tracker. Please try again.',
                    ],
                ]);
            }

            if ($isWorkassist) {
                $this->saveWorkassistCommonProfile(
                    $state['identity'],
                    array_intersect_key(
                        $response['tracker_values'],
                        $trackerValues
                    ),
                    (int) $actor->id
                );
            }

            $response['tracker_id'] = $record->id;

            return $response;

        }, 3);
    }

    /*
    |--------------------------------------------------------------------------
    | Prepare Candidate Tracker
    |--------------------------------------------------------------------------
    */

    private function prepare(
        JobBasicDetail $job,
        User $actor,
        array $identity,
        array $incomingManualValues = [],
        bool $lock = false,
        array $incomingTrackerValues = [],
        bool $savingWorkassistTracker = false,
        bool $checkingWorkassistApproval = false
    ): array {
        $identity = $this->normalizeIdentity(
            $job,
            $actor,
            $identity
        );

        /*
        |--------------------------------------------------------------------------
        | Resolve Company Configuration
        |--------------------------------------------------------------------------
        */

        $job->load('companyDetail.company');

        $company = $job->companyDetail?->company;

        if (! $company) {
            throw ValidationException::withMessages([
                'company_id' => [
                    'Company details are not configured for this job.',
                ],
            ]);
        }

        $trackerFields = array_values(
            $company->tracker_fields ?? []
        );

        $manualFields = array_values(
            $company->manual_tracker_fields ?? []
        );

        if (empty($trackerFields)) {
            throw ValidationException::withMessages([
                'tracker_fields' => [
                    'Tracker fields are not configured for '
                    .$company->company_name
                    .'. Please update the company tracker configuration.',
                ],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Database Tracker Master
        |--------------------------------------------------------------------------
        */

        $fieldMaster = collect(
            app(
                BulkEmailApprovalTrackerService::class
            )->fieldMaster()
        )
            ->where('source', 'database')
            ->keyBy('key');

        foreach ($trackerFields as $field) {

            if (
                ! is_string($field)
                || ! $fieldMaster->has($field)
            ) {
                throw ValidationException::withMessages([
                    'tracker_fields' => [
                        'Invalid system tracker field in company configuration.',
                    ],
                ]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Candidate Job Tracker
        |--------------------------------------------------------------------------
        */

        $query = AtsCandidateJobTracker::query()
            ->where(
                'organization_id',
                $identity['organization_id']
            )
            ->where(
                'job_id',
                $identity['job_id']
            )
            ->where(
                'candidate_key',
                $identity['candidate_key']
            );

        if ($lock) {
            $query->lockForUpdate();
        }

        $record = $query->first();

        /*
        |--------------------------------------------------------------------------
        | Fetch Latest Candidate Profile Values
        |--------------------------------------------------------------------------
        */

        $isWorkassist = $identity['candidate_source'] === 'workassist_candidate';
        $sameCompanyRecord = $record
            && (int) $record->company_id === (int) $company->id;

        // The approval check reads the saved tracker only. The preview and
        // save still use the existing Workassist read API for prefilling.
        $commonProfile = $isWorkassist && ! $checkingWorkassistApproval
            ? $this->getWorkassistCommonProfile(
                (int) $identity['organization_id'],
                (int) $identity['external_candidate_id']
            )
            : [];

        $profileValues = $isWorkassist && $checkingWorkassistApproval
            ? []
            : $this->resolveCandidateValues($identity, $job);

        if ($isWorkassist && ! $checkingWorkassistApproval) {
            $profileValues = $this->fillWorkassistCommonFields(
                $profileValues,
                $commonProfile
            );
        }

        $savedSystemValues = [];

        if ($isWorkassist) {
            if ($sameCompanyRecord) {
                $savedSystemValues = array_intersect_key(
                    $record->tracker_values ?? [],
                    array_flip($trackerFields)
                );
            }

            // Saved, nonblank job-specific values take precedence over the
            // Workassist prefill. An empty saved value can still be prefilled
            // from Workassist, but remains incomplete in the database until saved.
            $localValues = $checkingWorkassistApproval
                ? $savedSystemValues
                : array_filter(
                    $savedSystemValues,
                    fn ($value) => $this->hasValue($value)
                );

            $profileValues = array_replace($profileValues, $localValues);

            if (! $checkingWorkassistApproval) {
                // Job title is derived from the selected ATS job, not user input.
                $profileValues['job_title'] = $job->job_title;
            }

            if (! empty($incomingTrackerValues)) {
                $profileValues = array_replace(
                    $profileValues,
                    $this->validateWorkassistTrackerValues(
                        $incomingTrackerValues,
                        $trackerFields
                    )
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Manual Values
        |--------------------------------------------------------------------------
        */

        $savedManualValues = [];

        if (
            $record
            && (int) $record->company_id === (int) $company->id
        ) {
            $savedManualValues = array_intersect_key(
                $record->manual_values ?? [],
                array_flip($manualFields)
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Incoming Manual Values
        |--------------------------------------------------------------------------
        */

        $validatedManualValues =
            $this->validateManualValues(
                $incomingManualValues,
                $manualFields
            );

        $manualValues = array_replace(
            $savedManualValues,
            $validatedManualValues
        );

        /*
        |--------------------------------------------------------------------------
        | Build Tracker Response
        |--------------------------------------------------------------------------
        */

        $trackerValues = [];

        $systemFieldsResponse = [];

        $manualFieldsResponse = [];

        $missingSystemFields = [];

        $missingManualFields = [];

        /*
        |--------------------------------------------------------------------------
        | System Tracker Fields
        |--------------------------------------------------------------------------
        */

        $canEditProfile =
            $identity['candidate_source'] === 'ats_candidate'
            && (
                (int) ($profileValues['_profile_created_by'] ?? 0)
                    === (int) $actor->id
                || (int) $actor->id === 1
                || $actor->hasRole('super-admin')
            );

        foreach ($trackerFields as $key) {

            $value = $profileValues[$key] ?? null;

            $label = $fieldMaster->get($key)['label'];

            $isFilled = $this->hasValue($value);

            $trackerValues[$key] = $value;

            $field = [
                'key' => $key,
                'label' => $label,
                'source' => 'database',
                'value' => $value,
                'is_required' => true,
                'is_filled' => $isFilled,
                'is_editable' => ($canEditProfile || $isWorkassist)
                    && $key !== 'job_title',
            ];

            $systemFieldsResponse[] = $field;

            if (! $isFilled) {
                $missingSystemFields[] = $field;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Manual Tracker Fields
        |--------------------------------------------------------------------------
        */

        foreach ($manualFields as $name) {

            $value = $manualValues[$name] ?? null;

            $isFilled = $this->hasValue($value);

            $field = [
                'key' => $name,
                'label' => $name,
                'source' => 'manual',
                'value' => $value,
                'is_required' => true,
                'is_filled' => $isFilled,
                'is_editable' => true,
            ];

            $manualFieldsResponse[] = $field;

            if (! $isFilled) {
                $missingManualFields[] = $field;
            }
        }

        $missingFields = array_merge(
            $missingSystemFields,
            $missingManualFields
        );

        $canSubmit = empty($missingFields);

        if ($isWorkassist && ! $savingWorkassistTracker) {
            // Search and preview must not report ready merely because the
            // unsaved Workassist prefill happens to have every required value.
            $savedTrackerComplete = $sameCompanyRecord
                && collect($trackerFields)->every(
                    fn ($key) => $this->hasValue($savedSystemValues[$key] ?? null)
                )
                && collect($manualFields)->every(
                    fn ($key) => $this->hasValue($savedManualValues[$key] ?? null)
                );

            $canSubmit = $canSubmit && $savedTrackerComplete;
        }

        $response = [

            'tracker_id' => $record?->id,

            'company_id' => (int) $company->id,

            'company_name' => $company->company_name,

            'job_id' => $identity['job_id'],

            'job_title' => $job->job_title,

            'job_source' => $identity['job_source'],

            'external_job_id' => $identity['external_job_id'],

            'candidate_id' => $identity['candidate_id'],

            'external_candidate_id' => $identity['external_candidate_id'],

            'candidate_source' => $identity['candidate_source'],

            'candidate_name' => $profileValues['full_name'] ?? null,

            'tracker_fields' => $systemFieldsResponse,

            'manual_tracker_fields' => $manualFieldsResponse,

            'tracker_values' => $trackerValues,

            'manual_values' => $manualValues,

            'missing_system_fields' => $missingSystemFields,

            'missing_manual_fields' => $missingManualFields,

            'missing_fields' => $missingFields,

            'total_system_fields' => count($trackerFields),
            'total_manual_fields' => count($manualFields),
            'total_fields' => count($trackerFields)
                + count($manualFields),
            'filled_system_fields_count' => count($trackerFields)
                - count($missingSystemFields),
            'filled_manual_fields_count' => count($manualFields)
                - count($missingManualFields),
            'filled_fields_count' => count($trackerFields)
                + count($manualFields)
                - count($missingFields),

            'missing_fields_count' => count($missingFields),

            'system_missing_fields_count' => count($missingSystemFields),

            'manual_missing_fields_count' => count($missingManualFields),

            'can_submit' => $canSubmit,

            'message' => $canSubmit
                ? 'All required tracker fields are complete.'
                : (
                    $isWorkassist && empty($missingFields)
                        ? 'Please save the Workassist candidate tracker before sending the CV for approval.'
                        : 'Please complete all required tracker fields before sending the CV for approval.'
                ),
        ];

        return [
            'record' => $record,
            'identity' => $identity,
            'response' => $response,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Normalize Job And Candidate Identity
    |--------------------------------------------------------------------------
    |
    | Job source and external job ID must come from the existing
    | verified controller context, not directly from untrusted input.
    |
    */

    private function normalizeIdentity(
        JobBasicDetail $job,
        User $actor,
        array $identity
    ): array {
        $jobSource = $identity['job_source'] ?? null;

        $candidateSource =
            $identity['candidate_source'] ?? null;

        $candidateId = isset($identity['candidate_id'])
            ? (int) $identity['candidate_id']
            : null;

        $externalCandidateId =
            isset($identity['external_candidate_id'])
                ? (int) $identity['external_candidate_id']
                : null;

        $externalJobId = isset($identity['external_job_id'])
            ? (int) $identity['external_job_id']
            : null;

        if (! in_array($jobSource, [
            'ats_jobs_only',
            'ats_posted_workassist_job',
        ], true)) {
            throw ValidationException::withMessages([
                'job_source' => ['Invalid job source.'],
            ]);
        }

        if (
            $jobSource === 'ats_posted_workassist_job'
            && $externalJobId < 1
        ) {
            throw ValidationException::withMessages([
                'external_job_id' => [
                    'Valid external job ID is required.',
                ],
            ]);
        }

        if ($jobSource === 'ats_jobs_only') {
            $externalJobId = null;
        }

        if (! in_array($candidateSource, [
            'ats_candidate',
            'workassist_candidate',
        ], true)) {
            throw ValidationException::withMessages([
                'candidate_source' => [
                    'Invalid candidate source.',
                ],
            ]);
        }

        if ($candidateSource === 'ats_candidate') {

            if (
                $candidateId < 1
                || $externalCandidateId !== null
            ) {
                throw ValidationException::withMessages([
                    'candidate_id' => [
                        'Valid ATS candidate ID is required and external candidate ID must be null.',
                    ],
                ]);
            }

            $candidateKey = 'ats:'.$candidateId;

        } else {

            if (
                $externalCandidateId < 1
                || $candidateId !== null
            ) {
                throw ValidationException::withMessages([
                    'external_candidate_id' => [
                        'Valid Workassist candidate ID is required and ATS candidate ID must be null.',
                    ],
                ]);
            }

            $candidateKey = 'wa:'.$externalCandidateId;
        }

        return [
            'organization_id' => (int) ($actor->organization_id ?? 1),

            'job_source' => $jobSource,

            'job_id' => (int) $job->id,

            'external_job_id' => $externalJobId,

            'candidate_source' => $candidateSource,

            'candidate_id' => $candidateId,

            'external_candidate_id' => $externalCandidateId,

            'candidate_key' => $candidateKey,
        ];
    }

    /**
     * Only call with a pipeline mapping already scoped by the caller.
     * Weak keys avoid re-fetching the same profile during one operation.
     */
    public function getWorkassistEmailProfile(
        CandidatePipelineMapping $mapping
    ): array {
        if (
            $mapping->candidate_source !== 'workassist_candidate'
            || (int) $mapping->external_candidate_id < 1
            || $mapping->candidate_id !== null
            || (int) $mapping->pipeline?->organization_id < 1
        ) {
            throw ValidationException::withMessages([
                'candidate_source' => 'Invalid Workassist candidate mapping.',
            ]);
        }

        static $profiles = null;
        $profiles ??= new \WeakMap;

        if (! isset($profiles[$mapping])) {
            $profiles[$mapping] = $this->fetchWorkassistCandidate(
                (int) $mapping->external_candidate_id
            );
        }

        return $profiles[$mapping];
    }

    public function getWorkassistEmailTrackerValues(
        CandidatePipelineMapping $mapping
    ): array {
        $mapping->loadMissing(['job.companyDetail.company', 'pipeline']);

        $job = $mapping->job;
        $company = $job?->companyDetail?->company;

        if (! $job || ! $company) {
            throw ValidationException::withMessages([
                'company_id' => 'Company details not found for this job.',
            ]);
        }

        $profile = $this->getWorkassistEmailProfile($mapping);
        $values = $this->resolveWorkassistValues(
            (int) $mapping->external_candidate_id,
            $job,
            $profile
        );

        // The actual Workassist response can expose current_location directly.
        if (! $this->hasValue($values['current_location'] ?? null)) {
            $values['current_location'] = $this->entityValue(
                data_get($profile, 'current_location')
            );
        }

        $values = $this->fillWorkassistCommonFields(
            $values,
            $this->getWorkassistCommonProfile(
                (int) $mapping->pipeline->organization_id,
                (int) $mapping->external_candidate_id
            )
        );

        $record = AtsCandidateJobTracker::query()
            ->where('organization_id', $mapping->pipeline->organization_id)
            ->where('job_id', $mapping->job_id)
            ->where('company_id', $company->id)
            ->where('candidate_source', 'workassist_candidate')
            ->where('candidate_key', 'wa:'.$mapping->external_candidate_id)
            ->first();

        $savedSystem = array_filter(
            array_intersect_key(
                $record?->tracker_values ?? [],
                BulkEmailApprovalTrackerService::AUTO_FIELDS
                    + BulkEmailApprovalTrackerService::OPTIONAL_FIELDS
            ),
            fn ($value) => $this->hasValue($value)
        );

        $savedManual = array_intersect_key(
            $record?->manual_values ?? [],
            BulkEmailApprovalTrackerService::MANUAL_FIELDS
        );

        $values = array_replace($values, $savedSystem, $savedManual);
        $values['job_title'] = $job->job_title;

        foreach ($values as $key => $value) {
            if (! $this->hasValue($value)) {
                $values[$key] = null;
            }
        }

        return $values;
    }

    /**
     * Missing email-specific system values are ATS-local only.
     * CV-required fields retain their existing saved-tracker validation.
     */
    public function saveWorkassistEmailTracker(
        User $actor,
        CandidatePipelineMapping $mapping,
        array $selectedFields,
        array $trackerValues
    ): void {
        if ($trackerValues === []) {
            return;
        }

        if (
            $mapping->candidate_source !== 'workassist_candidate'
            || ! $this->canFillMissingEmailPrefillProfile($actor, $mapping)
        ) {
            throw ValidationException::withMessages([
                'tracker_values' => 'You are not authorized to edit this Workassist tracker.',
            ]);
        }

        DB::transaction(function () use (
            $actor, $mapping, $selectedFields, $trackerValues
        ) {
            // Serialize with the existing CV tracker writer.
            $job = JobBasicDetail::query()
                ->whereKey($mapping->job_id)
                ->lockForUpdate()
                ->firstOrFail();

            $job->load('companyDetail.company');
            $company = $job->companyDetail?->company;

            if (! $company) {
                throw ValidationException::withMessages([
                    'company_id' => 'Company details not found.',
                ]);
            }

            $mapping->setRelation('job', $job);

            $identity = $this->normalizeIdentity($job, $actor, [
                'job_source' => $mapping->job_source,
                'external_job_id' => $mapping->external_job_id,
                'candidate_source' => 'workassist_candidate',
                'candidate_id' => null,
                'external_candidate_id' => $mapping->external_candidate_id,
            ]);

            $record = AtsCandidateJobTracker::query()
                ->where('organization_id', $identity['organization_id'])
                ->where('job_id', $identity['job_id'])
                ->where('candidate_key', $identity['candidate_key'])
                ->lockForUpdate()
                ->first();

            $tracker = app(BulkEmailApprovalTrackerService::class);
            $selectedFields = $tracker->normalizeSelectedFields($selectedFields);

            $review = $tracker->buildCandidateReview($mapping, $selectedFields, []);

            $allowedFields = collect($tracker->fieldMaster())
                ->where('source', 'database')
                ->pluck('key')
                ->diff(['job_title'])
                ->intersect($selectedFields)
                ->intersect($review['missing_fields'])
                ->values()
                ->all();

            $validated = $this->validateWorkassistTrackerValues(
                $trackerValues,
                $allowedFields
            );

            foreach ($validated as $key => $value) {
                if (! $this->hasValue($value)) {
                    throw ValidationException::withMessages([
                        'tracker_values.'.$key => 'Please enter a valid value for this missing field.',
                    ]);
                }
            }

            $sameCompany = $record
                && (int) $record->company_id === (int) $company->id;

            $oldSystem = $sameCompany ? ($record->tracker_values ?? []) : [];
            $oldManual = $sameCompany ? $record->manual_values : null;
            $record ??= new AtsCandidateJobTracker;

            $record->fill(array_merge($identity, [
                'company_id' => $company->id,
                'tracker_values' => array_replace($oldSystem, $validated),
                'manual_values' => $oldManual,
                'updated_by' => $actor->id,
            ]));

            if (! $record->exists) {
                $record->created_by = $actor->id;
            }

            if (! $record->save()) {
                throw ValidationException::withMessages([
                    'tracker_values' => 'Unable to save Workassist email tracker.',
                ]);
            }

            $this->saveWorkassistCommonProfile(
                $identity,
                $validated,
                (int) $actor->id
            );
        }, 3);
    }

    private function getWorkassistCommonProfile(
        int $organizationId,
        int $externalCandidateId
    ): array {
        $saved = DB::table('ats_workassist_candidate_profiles')
            ->where('organization_id', $organizationId)
            ->where('external_candidate_id', $externalCandidateId)
            ->value('profile_values');

        return $this->filterWorkassistCommonFields(
            $saved === null ? [] : json_decode($saved, true, 512, JSON_THROW_ON_ERROR)
        );
    }

    private function filterWorkassistCommonFields(array $values): array
    {
        return array_filter(
            array_intersect_key(
                $values,
                array_flip(self::WORKASSIST_COMMON_FIELDS)
            ),
            fn ($value) => $this->hasValue($value)
        );
    }

    private function fillWorkassistCommonFields(
        array $profileValues,
        array $commonValues
    ): array {
        foreach ($commonValues as $key => $value) {
            // Live Workassist values remain authoritative when available.
            if (! $this->hasValue($profileValues[$key] ?? null)) {
                $profileValues[$key] = $value;
            }
        }

        return $profileValues;
    }

    // Called inside the existing tracker save transaction, never on preview
    // or CV approval validation. Only explicitly validated input is stored.
    private function saveWorkassistCommonProfile(
        array $identity,
        array $validatedValues,
        int $actorId
    ): void {
        if ($identity['candidate_source'] !== 'workassist_candidate') {
            return;
        }

        $values = $this->filterWorkassistCommonFields($validatedValues);

        if ($values === []) {
            return;
        }

        $key = [
            'organization_id' => (int) $identity['organization_id'],
            'external_candidate_id' => (int) $identity['external_candidate_id'],
        ];

        // The unique organization/candidate key also serializes first writes
        // from different jobs. Never replace another job's saved fields.
        DB::table('ats_workassist_candidate_profiles')->insertOrIgnore(
            array_merge($key, [
                'profile_values' => '{}',
                'created_by' => $actorId,
                'updated_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ])
        );

        $query = DB::table('ats_workassist_candidate_profiles')->where($key);
        $record = $query->lockForUpdate()->first();

        if (! $record) {
            throw ValidationException::withMessages([
                'tracker_values' => 'Unable to save Workassist common profile.',
            ]);
        }

        $existing = $this->filterWorkassistCommonFields(
            json_decode($record->profile_values, true, 512, JSON_THROW_ON_ERROR)
        );

        $query->update([
            'profile_values' => json_encode(
                array_replace($existing, $values),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
            ),
            'updated_by' => $actorId,
            'updated_at' => now(),
        ]);
    }

    public function canFillMissingEmailPrefillProfile(
        User $actor,
        CandidatePipelineMapping $mapping
    ): bool {
        if ($mapping->candidate_source === 'workassist_candidate') {
            if (
                (int) $actor->organization_id < 1
                || (int) $mapping->pipeline?->organization_id !== (int) $actor->organization_id
                || (int) $mapping->external_candidate_id < 1
                || $mapping->candidate_id !== null
            ) {
                return false;
            }

            return AtsJobInternalRecruiterResponsibility::canSendEmailApproval(
                $actor,
                (int) $mapping->job_id
            ) || AtsEmailPrefillRequestItem::query()
                ->where('candidate_pipeline_mapping_id', $mapping->id)
                ->where('sourced_by', $actor->id)
                ->whereNotNull('requested_at')
                ->whereHas('request', function ($query) use ($actor, $mapping) {
                    $query->where('organization_id', $actor->organization_id)
                        ->where('job_id', $mapping->job_id)
                        ->where('status', 'open');
                })
                ->exists();
        }

        $candidate = $mapping->candidate;

        return $mapping->candidate_source === 'ats_candidate'
            && $candidate !== null
            && (int) $actor->organization_id > 0
            && (int) $candidate->organization_id === (int) $actor->organization_id
            && (
                (int) $candidate->created_by === (int) $actor->id
                || (int) $actor->id === 1
                || $actor->hasRole('super-admin')
            );
    }

    public function fillMissingEmailPrefillProfile(
        User $actor,
        CandidatePipelineMapping $mapping,
        array $selectedFields,
        array $trackerValues
    ): void {
        if ($trackerValues === []) {
            return;
        }

        if ($mapping->candidate_source === 'workassist_candidate') {
            $this->saveWorkassistEmailTracker(
                $actor, $mapping, $selectedFields, $trackerValues
            );

            return;
        }

        if (
            $mapping->candidate_source !== 'ats_candidate'
            || ! $mapping->candidate_id
        ) {
            throw ValidationException::withMessages([
                'tracker_values' => [
                    'Only ATS candidate profiles can be updated from email prefill.',
                ],
            ]);
        }

        DB::transaction(function () use (
            $actor,
            $mapping,
            $selectedFields,
            $trackerValues
        ) {
            $candidate = Candidate::query()
                ->where('organization_id', $actor->organization_id)
                ->whereKey($mapping->candidate_id)
                ->lockForUpdate()
                ->firstOrFail();

            $mapping->setRelation(
                'candidate',
                $candidate->load([
                    'professionalDetail',
                    'skills',
                ])
            );

            if (
                ! $this->canFillMissingEmailPrefillProfile(
                    $actor,
                    $mapping
                )
            ) {
                throw ValidationException::withMessages([
                    'tracker_values' => [
                        'You are not authorized to edit this candidate profile.',
                    ],
                ]);
            }

            $tracker = app(
                BulkEmailApprovalTrackerService::class
            );

            $review = $tracker->buildCandidateReview(
                $mapping,
                $selectedFields,
                []
            );

            $allowedMissingFields = collect($tracker->fieldMaster())
                ->where('source', 'database')
                ->pluck('key')
                ->diff(['job_title'])
                ->intersect($selectedFields)
                ->intersect($review['missing_fields'])
                ->values()
                ->all();

            foreach ($trackerValues as $key => $value) {

                if (! in_array($key, $allowedMissingFields, true)) {
                    throw ValidationException::withMessages([
                        'tracker_values.'.$key => [
                            'This field is not selected, is not a candidate profile field, or is already filled. Please refresh the prefill details.',
                        ],
                    ]);
                }

                if (! $this->hasValue($value)) {
                    throw ValidationException::withMessages([
                        'tracker_values.'.$key => [
                            'Please enter a valid value for this missing field.',
                        ],
                    ]);
                }
            }

            $this->updateCandidateProfile(
                [
                    'organization_id' => (int) $actor->organization_id,
                    'candidate_source' => 'ats_candidate',
                    'candidate_id' => (int) $candidate->id,
                    'job_id' => (int) $mapping->job_id,
                ],
                $actor,
                $allowedMissingFields,
                $trackerValues
            );

        }, 3);
    }

    /*
    |--------------------------------------------------------------------------
    | Update Candidate Profile From Tracker
    |--------------------------------------------------------------------------
    */

    private function updateCandidateProfile(
        array $identity,
        User $actor,
        array $selectedFields,
        array $values
    ): void {

        if (
            $identity['candidate_source']
            !== 'ats_candidate'
        ) {
            throw ValidationException::withMessages([
                'tracker_values' => [
                    'Workassist system fields must be updated on the Workassist candidate profile.',
                ],
            ]);
        }

        $candidate = Candidate::query()
            ->where(
                'organization_id',
                $identity['organization_id']
            )
            ->whereKey($identity['candidate_id'])
            ->lockForUpdate()
            ->first();

        if (! $candidate) {
            throw ValidationException::withMessages([
                'candidate_id' => [
                    'ATS candidate not found.',
                ],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Preserve Existing Profile Edit Permission
        |--------------------------------------------------------------------------
        */

        if (
            (int) $candidate->created_by !== (int) $actor->id
            && (int) $actor->id !== 1
            && ! $actor->hasRole('super-admin')
        ) {
            throw ValidationException::withMessages([
                'tracker_values' => [
                    'You are not authorized to edit this candidate profile.',
                ],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Candidate Basic Fields
        |--------------------------------------------------------------------------
        */

        $candidateRules = [

            'full_name' => "required|string|max:150|regex:/^[\p{L}\p{M} .'\-]+$/u",

            'email' => [
                'required',
                'email:rfc,dns',
                'max:255',
                'regex:/@[^@\s]+\.[a-z]{2,63}$/iD',

                Rule::unique('ats_candidates', 'email')
                    ->where(
                        'organization_id',
                        $identity['organization_id']
                    )
                    ->ignore($candidate->id),
            ],

            'mobile_number' => [
                'required',
                'string',
                'digits:10',

                Rule::unique('ats_candidates', 'mobile_number')
                    ->where(
                        'organization_id',
                        $identity['organization_id']
                    )
                    ->ignore($candidate->id),
            ],

            'gender' => 'required|string|max:50',

            'date_of_birth' => 'nullable|date|before:today',

            'current_location' => 'required|string|max:255',

            'notice_period' => 'required|string|max:100',

            'current_ctc' => 'required|numeric|min:0',
        ];

        /*
        |--------------------------------------------------------------------------
        | Professional Fields
        |--------------------------------------------------------------------------
        */

        $professionalRules = [

            'current_company' => 'required|string|max:255',

            'current_job_title' => 'required|string|max:255',

            'total_experience' => 'required|numeric|min:0',

            'relevant_experience' => 'nullable|numeric|min:0',

            'expected_ctc' => 'nullable|numeric|min:0',

            'variable_pay' => 'nullable|numeric|min:0',

            'preferred_location' => 'nullable|string|max:255',

            'highest_education' => 'nullable|string|max:255',

            'reason_for_job_change' => 'nullable|string',

            'last_3_years_rating' => 'nullable|array',
        ];

        $fieldRules = array_merge(
            $candidateRules,
            $professionalRules,
            [
                'skills' => 'required|array|min:5',
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Allow Only Company Configured Fields
        |--------------------------------------------------------------------------
        */

        $rules = [];

        foreach ($values as $key => $value) {

            if (
                ! in_array($key, $selectedFields, true)
                || ! array_key_exists($key, $fieldRules)
            ) {
                throw ValidationException::withMessages([
                    'tracker_values.'.$key => [
                        $key.' is not an editable tracker field for this company.',
                    ],
                ]);
            }

            $rules['tracker_values.'.$key] =
                $fieldRules[$key];
        }

        /*
        |--------------------------------------------------------------------------
        | Skills Validation
        |--------------------------------------------------------------------------
        */

        if (array_key_exists('skills', $values)) {

            $rules['tracker_values.skills.*'] =
                'required|string|max:100|distinct:ignore_case';
        }

        /*
        |--------------------------------------------------------------------------
        | Performance Ratings Validation
        |--------------------------------------------------------------------------
        */

        if (
            array_key_exists(
                'last_3_years_rating',
                $values
            )
        ) {

            $rules['tracker_values.last_3_years_rating.*'] =
                'required|array:year,rating';

            $rules['tracker_values.last_3_years_rating.*.year'] =
                'required|integer|min:1900|max:'
                .now()->year
                .'|distinct';

            $rules['tracker_values.last_3_years_rating.*.rating'] =
                'required|string|max:100';
        }

        $validated = Validator::make(
            [
                'tracker_values' => $values,
            ],
            $rules,
            [
                'tracker_values.email.unique' => 'This email already exists for this organization.',

                'tracker_values.mobile_number.unique' => 'This mobile number already exists for this organization.',
            ]
        )->validate()['tracker_values'] ?? [];

        /*
        |--------------------------------------------------------------------------
        | Existing Values For Audit
        |--------------------------------------------------------------------------
        */

        $before = $this->profileAuditSnapshot(
            $candidate
        );

        /*
        |--------------------------------------------------------------------------
        | Update Only Provided Basic Fields
        |--------------------------------------------------------------------------
        */

        $candidateValues = array_intersect_key(
            $validated,
            $candidateRules
        );

        try {

            if (! empty($candidateValues)) {
                $candidate->update($candidateValues);
            }

            /*
            |--------------------------------------------------------------------------
            | Update Only Provided Professional Fields
            |--------------------------------------------------------------------------
            */

            $professionalValues = array_intersect_key(
                $validated,
                $professionalRules
            );

            if (
                array_key_exists(
                    'last_3_years_rating',
                    $professionalValues
                )
            ) {

                $professionalValues['performance_ratings'] =
                    $professionalValues['last_3_years_rating'];

                unset(
                    $professionalValues['last_3_years_rating']
                );
            }

            if (! empty($professionalValues)) {

                CandidateProfessionalDetail::updateOrCreate(
                    [
                        'candidate_id' => $candidate->id,
                    ],
                    $professionalValues
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Update Skills Only If Provided
            |--------------------------------------------------------------------------
            */

            if (array_key_exists('skills', $validated)) {

                CandidateSkill::query()
                    ->where(
                        'candidate_id',
                        $candidate->id
                    )
                    ->delete();

                foreach ($validated['skills'] as $skill) {

                    CandidateSkill::create([
                        'candidate_id' => $candidate->id,
                        'skill_name' => $skill,
                    ]);
                }
            }

        } catch (QueryException $e) {

            if (str_contains(
                $e->getMessage(),
                'ats_candidates_org_email_unique'
            )) {
                throw ValidationException::withMessages([
                    'tracker_values.email' => [
                        'This email already exists for this organization.',
                    ],
                ]);
            }

            if (str_contains(
                $e->getMessage(),
                'ats_candidates_org_mobile_unique'
            )) {
                throw ValidationException::withMessages([
                    'tracker_values.mobile_number' => [
                        'This mobile number already exists for this organization.',
                    ],
                ]);
            }

            throw $e;
        }

        /*
        |--------------------------------------------------------------------------
        | Candidate Profile Audit Log
        |--------------------------------------------------------------------------
        */

        $after = $this->profileAuditSnapshot(
            $candidate
        );

        $changes = [];

        foreach ($after as $section => $value) {

            if ($before[$section] !== $value) {

                $changes[$section] = [
                    'old' => $before[$section],
                    'new' => $value,
                ];
            }
        }

        if (! empty($changes)) {

            AuditLogService::log(
                'candidates',
                'candidate',
                (int) $candidate->id,
                'updated',
                $actor,
                [
                    'created_by' => $candidate->created_by,
                    'source' => 'manual_edit',
                    'job_id' => $identity['job_id'],
                    'changed_fields' => $changes,
                ],
                (int) $candidate->organization_id
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Candidate Profile Audit Snapshot
    |--------------------------------------------------------------------------
    */

    private function profileAuditSnapshot(
        Candidate $candidate
    ): array {

        $candidate = $candidate->fresh()->load([
            'professionalDetail',
            'skills',
        ]);

        return [
            'candidate' => $candidate->getAttributes(),

            'professional_details' => $candidate->professionalDetail?->getAttributes(),

            'skills' => $candidate->skills
                ->pluck('skill_name')
                ->sort()
                ->values()
                ->all(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Candidate Values
    |--------------------------------------------------------------------------
    */

    private function resolveCandidateValues(
        array $identity,
        JobBasicDetail $job
    ): array {

        if (
            $identity['candidate_source']
            === 'workassist_candidate'
        ) {
            return $this->resolveWorkassistValues(
                (int) $identity['external_candidate_id'],
                $job
            );
        }

        $candidate = Candidate::query()
            ->with([
                'professionalDetail',
                'skills',
            ])
            ->where(
                'organization_id',
                $identity['organization_id']
            )
            ->find($identity['candidate_id']);

        if (! $candidate) {
            throw ValidationException::withMessages([
                'candidate_id' => [
                    'ATS candidate not found.',
                ],
            ]);
        }

        $professional = $candidate->professionalDetail;

        return [
            // Internal permission metadata; not a selected tracker field.
            '_profile_created_by' => (int) $candidate->created_by,

            'full_name' => $candidate->full_name,

            'current_company' => $professional?->current_company,

            'current_job_title' => $professional?->current_job_title,

            'job_title' => $job->job_title,

            'gender' => $candidate->gender,

            'mobile_number' => $candidate->mobile_number,

            'email' => $candidate->email,

            'date_of_birth' => $candidate->date_of_birth instanceof \DateTimeInterface
                    ? $candidate->date_of_birth->format('Y-m-d')
                    : $candidate->date_of_birth,

            'current_ctc' => $candidate->current_ctc,

            'variable_pay' => $professional?->variable_pay,

            'expected_ctc' => $professional?->expected_ctc,

            'current_location' => $candidate->current_location,

            'preferred_location' => $professional?->preferred_location,

            'total_experience' => $professional?->total_experience,

            'relevant_experience' => $professional?->relevant_experience,

            'highest_education' => $professional?->highest_education,

            'notice_period' => $candidate->notice_period,

            'skills' => $candidate->skills
                ->pluck('skill_name')
                ->filter(fn ($value) => $this->hasValue($value)
                )
                ->values()
                ->all(),

            'last_3_years_rating' => $this->normalizeRatings(
                $professional?->performance_ratings
            ),

            'reason_for_job_change' => $professional?->reason_for_job_change,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Workassist Candidate Values
    |--------------------------------------------------------------------------
    */

    private function resolveWorkassistValues(
        int $candidateId,
        JobBasicDetail $job,
        ?array $candidate = null
    ): array {
        $candidate = $candidate ?? $this->fetchWorkassistCandidate(
            $candidateId
        );

        $personal = data_get(
            $candidate,
            'personal_details'
        ) ?? data_get(
            $candidate,
            'personalDetails',
            []
        );

        $professional = data_get(
            $candidate,
            'professional_details'
        ) ?? data_get(
            $candidate,
            'professionalDetails',
            []
        );

        $employment = collect(
            data_get($candidate, 'employment', [])
        );

        $currentEmployment = $employment
            ->firstWhere('is_currently_working', 1)
            ?? [];

        $preferredJob = collect(
            data_get($candidate, 'preferred_jobs')
            ?? data_get($candidate, 'preferredJobs', [])
        )->first() ?? [];

        $fullName = trim(implode(' ', array_filter([
            data_get($candidate, 'first_name'),
            data_get($candidate, 'middle_name'),
            data_get($candidate, 'last_name'),
        ])));

        return [

            'full_name' => $fullName !== ''
                ? $fullName
                : (
                    data_get($candidate, 'full_name')
                    ?? data_get($candidate, 'name')
                ),

            'current_company' => $this->entityValue(
                data_get($currentEmployment, 'company')
                ?? data_get($candidate, 'current_company')
                ?? data_get($professional, 'current_company')
            ),

            'current_job_title' => $this->entityValue(
                data_get($currentEmployment, 'job_role')
                ?? data_get($currentEmployment, 'jobRole')
                ?? data_get($candidate, 'current_job_title')
                ?? data_get($professional, 'current_job_title')
            ),

            'job_title' => $job->job_title,

            'gender' => $this->entityValue(
                data_get($personal, 'gender')
                ?? data_get($candidate, 'gender')
            ),

            'mobile_number' => data_get($candidate, 'mobile_number'),

            'email' => data_get($candidate, 'email'),

            'date_of_birth' => data_get($personal, 'date_of_birth')
                ?? data_get($candidate, 'date_of_birth'),

            'current_ctc' => data_get($professional, 'current_ctc')
                ?? data_get($candidate, 'current_ctc_raw')
                ?? data_get($candidate, 'current_ctc'),

            'variable_pay' => data_get($professional, 'variable_pay')
                ?? data_get($candidate, 'variable_pay'),

            'expected_ctc' => data_get($preferredJob, 'expected_ctc')
                ?? data_get($professional, 'expected_ctc')
                ?? data_get($candidate, 'expected_ctc'),

            'current_location' => $this->entityValue(
                data_get($personal, 'city')
                ?? data_get($personal, 'current_location')
                ?? data_get($candidate, 'location')
            ),

            'preferred_location' => $this->entityValue(
                data_get($professional, 'preferred_location')
                ?? data_get($preferredJob, 'preferred_location')
                ?? data_get($candidate, 'preferred_location')
            ),

            'total_experience' => data_get($professional, 'total_experience')
                ?? data_get($candidate, 'total_experience')
                ?? data_get($candidate, 'experience'),

            'relevant_experience' => data_get($professional, 'relevant_experience')
                ?? data_get($candidate, 'relevant_experience'),

            'highest_education' => $this->entityValue(
                data_get($professional, 'highest_education')
                ?? data_get($candidate, 'highest_education')
            ),

            'notice_period' => $this->entityValue(
                data_get($professional, 'joining_availability')
                ?? data_get($candidate, 'notice_period')
            ),

            'skills' => collect(
                data_get($professional, 'skills')
                ?? data_get($candidate, 'skills', [])
            )
                ->map(fn ($skill) => $this->entityValue($skill)
                )
                ->filter(fn ($value) => $this->hasValue($value)
                )
                ->unique()
                ->values()
                ->all(),

            'last_3_years_rating' => $this->normalizeRatings(
                data_get($professional, 'performance_ratings')
                ?? data_get($candidate, 'performance_ratings')
            ),

            'reason_for_job_change' => data_get($professional, 'reason_for_job_change')
                ?? data_get($candidate, 'reason_for_job_change'),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Fetch Latest Workassist Candidate Details
    |--------------------------------------------------------------------------
    */

    private function fetchWorkassistCandidate(
        int $candidateId
    ): array {
        $url = rtrim(
            (string) env('WORKASSIST_API_URL'),
            '/'
        ).'/api/v1/ats/job-seekers-details';

        $authKey = env('WORKASSIST_ATS_AUTH_KEY');

        if (
            ! filter_var($url, FILTER_VALIDATE_URL)
            || blank($authKey)
        ) {
            throw ValidationException::withMessages([
                'external_candidate_id' => [
                    'Workassist candidate API configuration is missing.',
                ],
            ]);
        }

        try {
            $response = Http::connectTimeout(5)
                ->timeout(15)
                ->withHeaders([
                    'authkey' => $authKey,
                    'Accept' => 'application/json',
                ])
                ->post($url, [
                    'job_seeker_ids' => [$candidateId],
                ]);

        } catch (\Exception $e) {

            throw ValidationException::withMessages([
                'external_candidate_id' => [
                    'Unable to retrieve Workassist candidate details. Please try again.',
                ],
            ]);
        }

        if (
            ! $response->successful()
            || (int) data_get(
                $response->json(),
                'status'
            ) !== 200
        ) {
            throw ValidationException::withMessages([
                'external_candidate_id' => [
                    'Unable to verify the latest Workassist candidate details.',
                ],
            ]);
        }

        $items = data_get(
            $response->json(),
            'data',
            []
        );

        if (isset($items['job_seekers'])) {

            $items = data_get(
                $items,
                'job_seekers.data',
                data_get($items, 'job_seekers', [])
            );
        }

        if (
            isset($items['data'])
            && is_array($items['data'])
        ) {
            $items = $items['data'];
        }

        if (is_array($items)) {

            foreach ($items as $candidate) {

                if (
                    is_array($candidate)
                    && (int) data_get(
                        $candidate,
                        'id'
                    ) === $candidateId
                ) {
                    return $candidate;
                }
            }
        }

        throw ValidationException::withMessages([
            'external_candidate_id' => [
                'Workassist candidate not found.',
            ],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Workassist Job-Specific System Values
    |--------------------------------------------------------------------------
    |
    | These values are persisted only in ATS-local job/common trackers.
    | Do not apply ATS candidate uniqueness rules or update Workassist profiles.
    |
    */

    private function validateWorkassistTrackerValues(
        array $values,
        array $allowedFields
    ): array {
        $fieldRules = [
            'full_name' => 'nullable|string|max:150',
            'email' => 'nullable|email:rfc|max:255',
            'mobile_number' => 'nullable|string|digits:10',
            'gender' => 'nullable|string|max:50',
            'date_of_birth' => 'nullable|date|before:today',
            'current_location' => 'nullable|string|max:255',
            'notice_period' => 'nullable|string|max:100',
            'current_ctc' => 'nullable|numeric|min:0',
            'current_company' => 'nullable|string|max:255',
            'current_job_title' => 'nullable|string|max:255',
            'total_experience' => 'nullable|numeric|min:0',
            'relevant_experience' => 'nullable|numeric|min:0',
            'expected_ctc' => 'nullable|numeric|min:0',
            'variable_pay' => 'nullable|numeric|min:0',
            'preferred_location' => 'nullable|string|max:255',
            'highest_education' => 'nullable|string|max:255',
            'reason_for_job_change' => 'nullable|string|max:5000',
            'skills' => 'nullable|array',
            'last_3_years_rating' => 'nullable|array',
        ];

        $rules = [];

        foreach ($values as $key => $value) {
            if (! in_array($key, $allowedFields, true) || $key === 'job_title') {
                throw ValidationException::withMessages([
                    'tracker_values.'.$key => [
                        $key.' is not an editable tracker field for this company.',
                    ],
                ]);
            }

            // prepare() has already validated the configured fields against
            // the database tracker master. New text fields remain supported.
            $rules['tracker_values.'.$key] =
                $fieldRules[$key] ?? 'nullable|string|max:5000';

            if (is_string($value)) {
                $values[$key] = trim($value);
                if ($values[$key] === '') {
                    $values[$key] = null;
                }
            }
        }

        if (array_key_exists('skills', $values)) {
            $rules['tracker_values.skills.*'] =
                'required|string|max:100|distinct:ignore_case';
        }

        if (array_key_exists('last_3_years_rating', $values)) {
            $rules['tracker_values.last_3_years_rating.*'] =
                'required|array:year,rating';

            $rules['tracker_values.last_3_years_rating.*.year'] =
                'required|integer|min:1900|max:'.now()->year.'|distinct';

            $rules['tracker_values.last_3_years_rating.*.rating'] =
                'required|string|max:100';
        }

        return Validator::make(
            ['tracker_values' => $values],
            $rules
        )->validate()['tracker_values'] ?? [];
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Manual Values
    |--------------------------------------------------------------------------
    */

    private function validateManualValues(
        array $values,
        array $allowedFields
    ): array {
        $validated = [];

        $errors = [];

        foreach ($values as $key => $value) {

            if (! in_array($key, $allowedFields, true)) {

                $errors['manual_values.'.$key] = [
                    $key.' is not configured as a manual tracker field for this company.',
                ];

                continue;
            }

            if (
                $value !== null
                && (
                    ! is_string($value)
                    || mb_strlen($value) > 5000
                )
            ) {
                $errors['manual_values.'.$key] = [
                    $key.' must be a valid text value with a maximum of 5000 characters.',
                ];

                continue;
            }

            $validated[$key] = is_string($value)
                ? trim($value)
                : null;
        }

        if (! empty($errors)) {
            throw ValidationException::withMessages(
                $errors
            );
        }

        return $validated;
    }

    /*
    |--------------------------------------------------------------------------
    | Proper Missing Fields Message
    |--------------------------------------------------------------------------
    */

    private function throwMissingFields(
        array $response
    ): void {
        $labels = collect(
            $response['missing_fields']
        )->pluck('label')->implode(', ');

        $candidateName =
            $response['candidate_name'] ?? 'Candidate';

        $isWorkassist =
            ($response['candidate_source'] ?? null) === 'workassist_candidate';

        $errors = [
            'tracker_fields' => [
                $candidateName
                .($isWorkassist
                    ? ': Please complete and save the required Workassist candidate tracker fields before sending for CV approval. Missing saved fields: '
                    : ': Please complete the required tracker fields before sending for CV approval. Missing fields: ')
                .$labels.'.',
            ],
        ];

        foreach (
            $response['missing_system_fields'] as $field
        ) {
            $errors['tracker_values.'.$field['key']] = [
                $field['label']
                .($isWorkassist
                    ? ' is required. Please fill and save the value in the ATS job tracker.'
                    : ' is required. Please update the candidate profile.'),
            ];
        }

        foreach (
            $response['missing_manual_fields'] as $field
        ) {
            $errors['manual_values.'.$field['key']] = [
                $field['label']
                .' is required. Please complete the manual tracker field.',
            ];
        }

        throw ValidationException::withMessages(
            $errors
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Normalize Performance Ratings
    |--------------------------------------------------------------------------
    */

    private function normalizeRatings($ratings): array
    {
        if (is_string($ratings)) {
            $ratings = json_decode($ratings, true);
        }

        if (! is_array($ratings)) {
            return [];
        }

        return collect($ratings)
            ->filter(function ($rating) {

                return is_array($rating)
                    && $this->hasValue($rating['year'] ?? null)
                    && $this->hasValue($rating['rating'] ?? null);
            })
            ->values()
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Workassist Entity Value
    |--------------------------------------------------------------------------
    */

    private function entityValue($value)
    {
        if (is_array($value)) {

            return $value['name']
                ?? $value['city_name']
                ?? $value['title']
                ?? $value['company_name']
                ?? $value['skill_name']
                ?? null;
        }

        return $value;
    }

    /*
    |--------------------------------------------------------------------------
    | Check Whether Value Is Complete
    |--------------------------------------------------------------------------
    */

    private function hasValue($value): bool
    {
        if ($value === null) {
            return false;
        }

        if (is_string($value)) {

            return ! in_array(
                strtolower(trim($value)),
                [
                    '',
                    'not updated',
                    'null',
                ],
                true
            );
        }

        if (is_array($value)) {

            foreach ($value as $item) {

                if ($this->hasValue($item)) {
                    return true;
                }
            }

            return false;
        }

        // Numeric zero is a valid value.
        return is_numeric($value);
    }
}
