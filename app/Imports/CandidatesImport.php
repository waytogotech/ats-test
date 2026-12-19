<?php

namespace App\Imports;

use App\Models\Candidates\Candidate;
use App\Models\Candidates\CandidateFileProcess;
use App\Models\Candidates\CandidateProfessionalDetail;
use App\Models\Candidates\CandidateSkill;
use App\Models\Candidates\CandidateTag;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\RegistersEventListeners;
use Maatwebsite\Excel\Events\AfterImport;
use Throwable;

class CandidatesImport implements ToCollection, WithHeadingRow, WithChunkReading, ShouldQueue, SkipsEmptyRows, WithEvents
{
    use RegistersEventListeners;
    public int $processId;
    public int $createdBy;
    public int $organizationId;

    public int $timeout = 3600;
    public int $tries = 1;

    public function __construct(int $processId, int $createdBy, int $organizationId)
    {
        $this->processId = $processId;
        $this->createdBy = $createdBy;
        $this->organizationId = $organizationId;
    }

    public function collection(Collection $rows): void
    {
        $process = CandidateFileProcess::find($this->processId);

        if (! $process) {
            return;
        }

        $process->update([
            'status' => 'processing',
            'started_at' => $process->started_at ?: now(),
        ]);

        $success = 0;
        $failed = 0;
        $errors = $process->errors ?? [];
        $baseProcessedRows = (int) $process->processed_rows;

        foreach ($rows as $index => $row) {
            $rowNumber = $baseProcessedRows + $index + 2;

            $data = collect($row)
                ->mapWithKeys(function ($value, $key) {
                    $normalizedKey = trim((string) $key);
                    $normalizedValue = is_string($value) ? trim($value) : $value;

                    return [$normalizedKey => $normalizedValue];
                })
                ->toArray();

            $status = strtolower((string) ($data['status'] ?? 'active'));
            $status = in_array($status, ['draft', 'active', 'inactive'], true)
                ? $status
                : 'active';

            $validator = Validator::make($data, [
                'status' => 'nullable|in:draft,active,inactive',
               'full_name' => $status === 'draft'
    ? ['nullable', 'string', 'max:150', 'regex:/^[\p{L}\p{M}\s.\'-]+$/u']
    : ['required', 'string', 'max:150', 'regex:/^[\p{L}\p{M}\s.\'-]+$/u'],

'email' => $status === 'draft'
    ? ['nullable', 'email', 'max:255', 'regex:/^[^@\s]+@[^@\s]+\.(?!www$)[a-z]{2,}$/i']
    : ['required', 'email', 'max:255', 'regex:/^[^@\s]+@[^@\s]+\.(?!www$)[a-z]{2,}$/i'],

'mobile_country_code' => $status === 'draft'
    ? 'nullable|string|max:10'
    : 'required|string|max:10',

'mobile_number' => $status === 'draft'
    ? 'nullable|digits:10'
    : 'required|digits:10',
                'current_location' => 'nullable|string|max:255',
                'notice_period' => 'nullable|string|max:100',
                'gender' => 'nullable|string|max:50',
                'date_of_birth' => 'nullable|date',
                'linkedin_profile' => 'nullable|string|max:500',
                'current_ctc' => 'nullable|numeric|min:0',
                'current_ctc_currency' => 'nullable|string|max:20',
                'current_ctc_unit' => 'nullable|string|max:20',
                'source' => 'nullable|string|max:100',
                'current_job_status' => 'nullable|string|max:100',
                'relocation_preference' => 'nullable|string|max:100',
                'notes' => 'nullable|string|max:500',
                'current_job_title' => 'nullable|string|max:255',
                'current_company' => 'nullable|string|max:255',
                'total_experience' => 'nullable|numeric|min:0',
                'relevant_experience' => 'nullable|numeric|min:0',
                'highest_education' => 'nullable|string|max:255',
                'expected_ctc' => 'nullable|numeric|min:0',
                'expected_ctc_currency' => 'nullable|string|max:20',
                'expected_ctc_unit' => 'nullable|string|max:20',
                'preferred_location' => 'nullable|string|max:255',
                'skills' => 'nullable|string',
                'tags' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                $failed++;
                $errors[] = [
                    'row' => $rowNumber,
                    'email' => $data['email'] ?? null,
                    'mobile_number' => $data['mobile_number'] ?? null,
                    'type' => 'validation',
                    'errors' => $validator->errors()->toArray(),
                ];

                continue;
            }

            $email = $this->nullableString($data['email'] ?? null);
            $mobileNumber = $this->nullableString($data['mobile_number'] ?? null);

            $duplicateQuery = Candidate::query()
                ->where('organization_id', $this->organizationId)
                ->where(function ($query) use ($email, $mobileNumber) {
                    $hasCondition = false;

                    if ($email !== null) {
                        $query->whereRaw('LOWER(email) = ?', [mb_strtolower($email)]);
                        $hasCondition = true;
                    }

                    if ($mobileNumber !== null) {
                        if ($hasCondition) {
                            $query->orWhere('mobile_number', $mobileNumber);
                        } else {
                            $query->where('mobile_number', $mobileNumber);
                        }
                    }
                });

            $duplicateCandidate = ($email !== null || $mobileNumber !== null)
                ? $duplicateQuery->first()
                : null;

            if ($duplicateCandidate) {
                $failed++;
                $duplicateFields = [];

                if (
                    $email !== null &&
                    mb_strtolower((string) $duplicateCandidate->email) === mb_strtolower($email)
                ) {
                    $duplicateFields[] = 'email';
                }

                if (
                    $mobileNumber !== null &&
                    (string) $duplicateCandidate->mobile_number === $mobileNumber
                ) {
                    $duplicateFields[] = 'mobile_number';
                }

                $errors[] = [
                    'row' => $rowNumber,
                    'email' => $email,
                    'mobile_number' => $mobileNumber,
                    'type' => 'duplicate',
                    'errors' => [
                        'Candidate skipped because duplicate ' .
                        implode(' and ', $duplicateFields ?: ['record']) .
                        ' already exists.',
                    ],
                ];

                continue;
            }

            try {
                DB::transaction(function () use ($data, $status, $email, $mobileNumber) {
                    $candidate = Candidate::create([
                        'organization_id' => $this->organizationId,
                        'created_by' => $this->createdBy,
                        'full_name' => $this->nullableString($data['full_name'] ?? null),
                        'email' => $email,
                        'mobile_country_code' => $this->nullableString($data['mobile_country_code'] ?? null) ?: '+91',
                        'mobile_number' => $mobileNumber,
                        'current_location' => $this->nullableString($data['current_location'] ?? null),
                        'notice_period' => $this->nullableString($data['notice_period'] ?? null),
                        'gender' => $this->nullableString($data['gender'] ?? null),
                        'date_of_birth' => $this->parseDate($data['date_of_birth'] ?? null),
                        'linkedin_profile' => $this->nullableString($data['linkedin_profile'] ?? null),
                        'current_ctc' => $this->nullableNumber($data['current_ctc'] ?? null),
                        'current_ctc_currency' => $this->nullableString($data['current_ctc_currency'] ?? null) ?: 'INR',
                        'current_ctc_unit' => $this->nullableString($data['current_ctc_unit'] ?? null) ?: 'LPA',
                        'source' => $this->nullableString($data['source'] ?? null) ?: 'Import',
                        'current_job_status' => $this->nullableString($data['current_job_status'] ?? null),
                        'relocation_preference' => $this->nullableString($data['relocation_preference'] ?? null),
                        'notes' => $this->nullableString($data['notes'] ?? null),
                        'status' => $status,
                    ]);

                    CandidateProfessionalDetail::create([
                        'candidate_id' => $candidate->id,
                        'current_job_title' => $this->nullableString($data['current_job_title'] ?? null),
                        'current_company' => $this->nullableString($data['current_company'] ?? null),
                        'total_experience' => $this->nullableNumber($data['total_experience'] ?? null),
                        'relevant_experience' => $this->nullableNumber($data['relevant_experience'] ?? null),
                        'highest_education' => $this->nullableString($data['highest_education'] ?? null),
                        'expected_ctc' => $this->nullableNumber($data['expected_ctc'] ?? null),
                        'expected_ctc_currency' => $this->nullableString($data['expected_ctc_currency'] ?? null) ?: 'INR',
                        'expected_ctc_unit' => $this->nullableString($data['expected_ctc_unit'] ?? null) ?: 'LPA',
                        'preferred_location' => $this->nullableString($data['preferred_location'] ?? null),
                    ]);

                    foreach ($this->csvValues($data['skills'] ?? null) as $skill) {
                        CandidateSkill::create([
                            'candidate_id' => $candidate->id,
                            'skill_name' => $skill,
                        ]);
                    }

                    foreach ($this->csvValues($data['tags'] ?? null) as $tag) {
                        CandidateTag::create([
                            'candidate_id' => $candidate->id,
                            'tag_name' => $tag,
                        ]);
                    }
                });

                $success++;
            } catch (Throwable $e) {
                $failed++;
                $errors[] = [
                    'row' => $rowNumber,
                    'email' => $email,
                    'mobile_number' => $mobileNumber,
                    'type' => 'database',
                    'errors' => [$e->getMessage()],
                ];

                Log::error('Candidate import row failed.', [
                    'process_id' => $this->processId,
                    'row' => $rowNumber,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $process->refresh();

        $newProcessed = (int) $process->processed_rows + $rows->count();
        $newSuccess = (int) $process->success_rows + $success;
        $newFailed = (int) $process->failed_rows + $failed;

        $process->update([
            'processed_rows' => $newProcessed,
            'success_rows' => $newSuccess,
            'failed_rows' => $newFailed,
            'total_rows' => max((int) $process->total_rows, $newProcessed),
            'errors' => array_slice($errors, 0, 5000),
        ]);
    }

    /**
     * Runs after every queued chunk has completed successfully.
     */
    public static function afterImport(AfterImport $event): void
    {
        /** @var self $import */
        $import = $event->getConcernable();

        $process = CandidateFileProcess::find($import->processId);

        if (! $process || $process->status === 'failed') {
            return;
        }

        $process->refresh();

        $processedRows = (int) $process->processed_rows;
        $successRows = (int) $process->success_rows;
        $failedRows = (int) $process->failed_rows;

        $process->update([
            'status' => $failedRows > 0
                ? 'completed_with_errors'
                : 'completed',
            'total_rows' => max(
                (int) $process->total_rows,
                $processedRows,
                $successRows + $failedRows
            ),
            'processed_rows' => max($processedRows, $successRows + $failedRows),
            'completed_at' => now(),
        ]);
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function failed(Throwable $exception): void
    {
        CandidateFileProcess::where('id', $this->processId)->update([
            'status' => 'failed',
            'failure_message' => $exception->getMessage(),
            'completed_at' => now(),
        ]);
    }

    private function nullableString($value): ?string
    {
        if (is_null($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function nullableNumber($value)
    {
        if (is_null($value) || trim((string) $value) === '') {
            return null;
        }

        return is_numeric($value) ? $value : null;
    }

    private function parseDate($value): ?string
    {
        if (is_null($value) || trim((string) $value) === '') {
            return null;
        }

        return Carbon::parse($value)->format('Y-m-d');
    }

    private function csvValues($value): array
    {
        if (is_null($value) || trim((string) $value) === '') {
            return [];
        }

        return collect(explode(',', (string) $value))
            ->map(fn ($item) => trim($item))
            ->filter()
            ->unique(fn ($item) => mb_strtolower($item))
            ->values()
            ->toArray();
    }
}
