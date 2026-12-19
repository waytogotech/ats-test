<?php

namespace App\Jobs;

use App\Models\Candidates\Candidate;
use App\Models\Candidates\CandidateFileProcess;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ExportCandidatesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;
    public int $tries = 1;

    public function __construct(
        public int $processId,
        public int $organizationId,
        public array $visibleUserIds,
        public array $filters,
        public int $exportLimit = 5000,
        public int $startOffset = 0
    ) {
        $this->exportLimit = max(
            1,
            min($this->exportLimit, 5000)
        );

        $this->startOffset = max(
            0,
            $this->startOffset
        );
    }

    public function handle(): void
    {
        $process = CandidateFileProcess::findOrFail(
            $this->processId
        );

        $process->update([
            'status' => 'processing',
            'started_at' => now(),
            'failure_message' => null,
        ]);

        $candidateSource = $this->normalizeCandidateSource(
            $this->filters['candidate_source'] ?? 'all'
        );

        $selectedCandidateIds = collect(
            $this->filters['candidate_ids'] ?? []
        )
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->toArray();

        $hasSelectedCandidates = ! empty($selectedCandidateIds);

        $jobSource = $this->filters['job_source'] ?? 'all';

        $pipelineStageId =
            $this->filters['pipeline_stage_id']
            ?? $this->filters['stage_id']
            ?? null;

        $includeAtsCandidates = in_array(
            $candidateSource,
            ['all', 'ats_candidate'],
            true
        ) && in_array(
            $jobSource,
            [
                'all',
                'ats_jobs_only',
                'ats_posted_workassist_job',
            ],
            true
        );

        $includeWorkassistCandidates = in_array(
            $candidateSource,
            ['all', 'workassist_candidate'],
            true
        ) && in_array(
            $jobSource,
            [
                'all',
                'workassist_job',
                'ats_posted_workassist_job',
            ],
            true
        );

        if (! empty($this->filters['source'])) {
            if (
                strcasecmp(
                    trim((string) $this->filters['source']),
                    'Workassist'
                ) === 0
            ) {
                $includeAtsCandidates = false;
            } else {
                $includeWorkassistCandidates = false;
            }
        }

        foreach (['added_by', 'owner'] as $ownerFilter) {
            if (! isset($this->filters[$ownerFilter])) {
                continue;
            }

            $ownerValue = trim(
                (string) $this->filters[$ownerFilter]
            );

            if (strcasecmp($ownerValue, 'workassist') === 0) {
                $includeAtsCandidates = false;
            } else {
                $includeWorkassistCandidates = false;
            }
        }

        $relativePath = sprintf(
            'candidate-exports/%d/candidates-export-%d-%d-to-%d-%s.csv',
            $this->organizationId,
            $process->id,
            $this->startOffset,
            $this->startOffset + $this->exportLimit,
            now()->format('YmdHis')
        );

        $absolutePath = Storage::disk('local')->path(
            $relativePath
        );

        if (! is_dir(dirname($absolutePath))) {
            mkdir(
                dirname($absolutePath),
                0775,
                true
            );
        }

        $handle = fopen($absolutePath, 'w');

        if (! $handle) {
            throw new \RuntimeException(
                'Unable to create candidate export file.'
            );
        }

        fwrite($handle, "\xEF\xBB\xBF");

        fputcsv($handle, [
            'id',
            'candidate_source',
            'is_ats_registered',
            'is_workassist_registered',
            'name',
            'email',
            'mobile_number',
            'profile_image',
            'current_job_title',
            'current_company',
            'experience',
            'location',
            'work_mode',
            'skills',
            'current_ctc',
            'expected_ctc',
            'notice_period',
            'source',
            'job_source',
            'job_id',
            'external_job_id',
            'pipeline_id',
            'pipeline_name',
            'pipeline_stage_id',
            'stage_name',
            'stage_short_code',
            'owner_id',
            'owner_name',
            'owner_email',
            'status',
            'updated_at',
        ]);

        $processedRows = 0;

        try {
            /*
            |--------------------------------------------------------------------------
            | Build/count filtered ATS segment once
            |--------------------------------------------------------------------------
            */
            $atsQuery = null;
            $atsTotal = 0;

            if ($includeAtsCandidates) {
                $atsQuery = Candidate::query()
                    ->with([
                        'professionalDetail',
                        'skills',
                        'pipelineMappings.job:id,job_title,slug',
                        'pipelineMappings.pipeline:id,name',
                        'pipelineMappings.pipelineStage:id,pipeline_id,name,slug',
                        'creator:id,first_name,last_name,email',
                    ])
                    ->where(
                        'organization_id',
                        $this->organizationId
                    )
                    ->whereIn(
                        'created_by',
                        $this->visibleUserIds
                    );

                if (
                    $hasSelectedCandidates &&
                    $candidateSource === 'ats_candidate'
                ) {
                    $atsQuery->whereIn(
                        'id',
                        $selectedCandidateIds
                    );
                }

                $this->applyAtsCandidateFilters($atsQuery);

                $this->applyAtsPipelineFilters(
                    $atsQuery,
                    $jobSource,
                    $pipelineStageId
                );

                $atsTotal = (clone $atsQuery)->count();
            }

            /*
            |--------------------------------------------------------------------------
            | The combined sequence is ATS first, then Workassist.
            | start_offset is applied across that combined sequence.
            |--------------------------------------------------------------------------
            */
            $remainingLimit = $this->exportLimit;
            $combinedOffset = $hasSelectedCandidates
                ? 0
                : $this->startOffset;

            if (
                $includeAtsCandidates &&
                $atsQuery &&
                $combinedOffset < $atsTotal &&
                $remainingLimit > 0
            ) {
                $atsOffset = $combinedOffset;

                $atsTake = min(
                    $remainingLimit,
                    $atsTotal - $atsOffset
                );

                if (
                    $hasSelectedCandidates &&
                    $candidateSource === 'ats_candidate'
                ) {
                    $idsForOrder = implode(
                        ',',
                        array_map('intval', $selectedCandidateIds)
                    );

                    if ($idsForOrder !== '') {
                        $atsQuery->orderByRaw(
                            "FIELD(id, {$idsForOrder})"
                        );
                    }

                    $atsCandidates = $atsQuery
                        ->take($atsTake)
                        ->get();
                } else {
                    $this->applyAtsSorting($atsQuery);

                    $atsCandidates = $atsQuery
                        ->skip($atsOffset)
                        ->take($atsTake)
                        ->get();
                }

                foreach ($atsCandidates as $candidate) {
                    $this->writeAtsCandidateRow(
                        $handle,
                        $candidate,
                        $jobSource,
                        $pipelineStageId
                    );

                    $processedRows++;
                    $remainingLimit--;
                }

                $process->update([
                    'processed_rows' => $processedRows,
                    'success_rows' => $processedRows,
                ]);
            }

            /*
            | If start_offset already passed the ATS segment, continue from the
            | Workassist segment using offset = start_offset - atsTotal.
            */
            $workassistStartOffset = 0;

            if ($includeAtsCandidates) {
                $workassistStartOffset = max(
                    $combinedOffset - $atsTotal,
                    0
                );
            } else {
                $workassistStartOffset = $combinedOffset;
            }

            if (
                $includeWorkassistCandidates &&
                $remainingLimit > 0
            ) {
                if (
                    $hasSelectedCandidates &&
                    $candidateSource === 'workassist_candidate'
                ) {
                    $this->exportSelectedWorkassistCandidates(
                        $handle,
                        $process,
                        $processedRows,
                        $remainingLimit,
                        $selectedCandidateIds
                    );
                } else {
                    $this->exportWorkassistCandidates(
                        $handle,
                        $process,
                        $processedRows,
                        $remainingLimit,
                        $workassistStartOffset,
                        $jobSource,
                        $pipelineStageId
                    );
                }
            }

            fclose($handle);

            $actualEndOffset =
                $this->startOffset + $processedRows;

            /*
            | Replace reservation with actual rows. This releases unused daily
            | quota when fewer than 5,000 records remain.
            */
            $process->update([
                'status' => 'completed',
                'output_file_path' => $relativePath,
                'total_rows' => $processedRows,
                'processed_rows' => $processedRows,
                'success_rows' => $processedRows,
                'failed_rows' => 0,
                'requested_rows' => $processedRows,
                'end_offset' => $actualEndOffset,
                'completed_at' => now(),
            ]);

        } catch (Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            throw $e;
        }
    }

    private function writeAtsCandidateRow(
        $handle,
        $candidate,
        string $jobSource,
        $pipelineStageId
    ): void {
        $pipelineMapping = $candidate->pipelineMappings
            ->whereIn(
                'candidate_source',
                [
                    'ats_candidate',
                    'ats_registered',
                ]
            )
            ->when(
                $jobSource !== 'all',
                fn ($items) =>
                    $items->where(
                        'job_source',
                        $jobSource
                    )
            )
            ->when(
                ! empty($this->filters['job_id']),
                function ($items) use ($jobSource) {
                    $jobId = (int) $this->filters['job_id'];

                    if ($jobSource === 'workassist_job') {
                        return $items->where(
                            'external_job_id',
                            $jobId
                        );
                    }

                    if ($jobSource === 'all') {
                        return $items->filter(
                            fn ($item) =>
                                (int) $item->job_id === $jobId ||
                                (int) $item->external_job_id === $jobId
                        );
                    }

                    return $items->where(
                        'job_id',
                        $jobId
                    );
                }
            )
            ->when(
                ! empty($this->filters['pipeline_id']),
                fn ($items) =>
                    $items->where(
                        'pipeline_id',
                        (int) $this->filters['pipeline_id']
                    )
            )
            ->when(
                ! empty($pipelineStageId),
                fn ($items) =>
                    $items->where(
                        'pipeline_stage_id',
                        (int) $pipelineStageId
                    )
            )
            ->where('status', 'active')
            ->first();

        $ownerName = trim(
            ($candidate->creator?->first_name ?? '') .
            ' ' .
            ($candidate->creator?->last_name ?? '')
        );

        $experience =
            $candidate->professionalDetail?->total_experience;

        $experienceText = $experience
            ? (
                str_contains((string) $experience, 'Year')
                    ? $experience
                    : $experience . ' Years'
            )
            : (
                strcasecmp(
                    (string) $candidate->current_job_status,
                    'Fresher'
                ) === 0
                    ? 'Fresher'
                    : null
            );

        fputcsv($handle, [
            $candidate->id,
            'ats_candidate',
            1,
            0,
            $candidate->full_name,
            $candidate->email,
            trim(
                ($candidate->mobile_country_code ?? '') .
                ' ' .
                ($candidate->mobile_number ?? '')
            ),
            null,
            $candidate->professionalDetail?->current_job_title,
            $candidate->professionalDetail?->current_company,
            $experienceText,
            $candidate->current_location,
            Schema::hasColumn('ats_candidates', 'work_mode')
                ? ($candidate->work_mode ?? null)
                : null,
            $candidate->skills
                ?->pluck('skill_name')
                ->filter()
                ->unique()
                ->implode(', '),
            $this->formatCtc(
                $candidate->current_ctc,
                $candidate->current_ctc_currency,
                $candidate->current_ctc_unit
            ),
            $this->formatCtc(
                $candidate->professionalDetail?->expected_ctc,
                $candidate->professionalDetail?->expected_ctc_currency,
                $candidate->professionalDetail?->expected_ctc_unit
            ),
            $candidate->notice_period,
            $candidate->source ?: 'ATS',
            $pipelineMapping?->job_source,
            $pipelineMapping?->job_id,
            $pipelineMapping?->external_job_id,
            $pipelineMapping?->pipeline_id,
            $pipelineMapping?->pipeline?->name,
            $pipelineMapping?->pipeline_stage_id,
            $pipelineMapping?->pipelineStage?->name
                ?? $pipelineMapping?->stage,
            $pipelineMapping?->pipelineStage?->slug,
            $candidate->creator?->id,
            $ownerName ?: null,
            $candidate->creator?->email,
            $candidate->status,
            optional($candidate->updated_at)?->toISOString(),
        ]);
    }

    private function exportWorkassistCandidates(
        $handle,
        CandidateFileProcess $process,
        int &$processedRows,
        int &$remainingLimit,
        int $startOffset,
        string $jobSource,
        $pipelineStageId
    ): void {
        $offset = $startOffset;
        $batchSize = 500;

        while ($remainingLimit > 0) {
            /*
            | Always request stable batches of 500. If only fewer rows are
            | required, write only remainingLimit rows from the returned batch.
            */
            $payload = $this->workassistPayload(
                $batchSize,
                $offset,
                $jobSource,
                $pipelineStageId
            );

            $url = rtrim(
                env(
                    'WORKASSIST_API_URL',
                    'https://dev-api.workassist.tech'
                ),
                '/'
            ) . '/api/v1/ats/job-seekers';

            $response = Http::timeout(120)
                ->connectTimeout(15)
                ->retry(2, 1000)
                ->withHeaders([
                    'authkey' =>
                        env('WORKASSIST_ATS_AUTH_KEY'),
                    'Accept' => 'application/json',
                ])
                ->post($url, $payload);

            if (! $response->successful()) {
                throw new \RuntimeException(
                    'Workassist candidate export failed. Offset: ' .
                    $offset .
                    ', HTTP: ' .
                    $response->status()
                );
            }

            $rows = $this->extractWorkassistRows(
                $response->json()
            );

            if (empty($rows)) {
                break;
            }

            foreach ($rows as $candidate) {
                if ($remainingLimit <= 0) {
                    break;
                }

                $stage = data_get(
                    $candidate,
                    'stage',
                    []
                );

                $owner = data_get(
                    $candidate,
                    'owner',
                    []
                );

                $pipeline = data_get(
                    $candidate,
                    'pipeline_details',
                    []
                );

                fputcsv($handle, [
                    data_get($candidate, 'id'),
                    'workassist_candidate',
                    0,
                    1,
                    data_get($candidate, 'name')
                        ?? data_get(
                            $candidate,
                            'full_name'
                        ),
                    data_get($candidate, 'email'),
                    data_get(
                        $candidate,
                        'mobile_number'
                    ),
                    data_get(
                        $candidate,
                        'profile_image'
                    ),
                    data_get(
                        $candidate,
                        'current_job_title'
                    ),
                    data_get(
                        $candidate,
                        'current_company'
                    ),
                    data_get(
                        $candidate,
                        'experience'
                    ),
                    data_get(
                        $candidate,
                        'location'
                    ),
                    data_get(
                        $candidate,
                        'work_mode'
                    ),
                    collect(
                        data_get(
                            $candidate,
                            'skills',
                            []
                        )
                    )
                        ->filter()
                        ->implode(', '),
                    data_get(
                        $candidate,
                        'current_ctc'
                    ),
                    data_get(
                        $candidate,
                        'expected_ctc'
                    ),
                    data_get(
                        $candidate,
                        'notice_period'
                    ),
                    data_get(
                        $candidate,
                        'source',
                        'Workassist'
                    ),
                    data_get(
                        $candidate,
                        'job_source'
                    ),
                    data_get(
                        $candidate,
                        'job_id'
                    ),
                    data_get(
                        $candidate,
                        'external_job_id'
                    ),
                    data_get(
                        $pipeline,
                        'pipeline_id'
                    ),
                    data_get(
                        $pipeline,
                        'pipeline_name'
                    ),
                    data_get($stage, 'id'),
                    data_get($stage, 'name'),
                    data_get(
                        $stage,
                        'short_code'
                    ),
                    data_get($owner, 'id'),
                    data_get(
                        $owner,
                        'name',
                        'Workassist'
                    ),
                    data_get($owner, 'email'),
                    data_get(
                        $candidate,
                        'status'
                    ),
                    data_get(
                        $candidate,
                        'updated_at'
                    ),
                ]);

                $processedRows++;
                $remainingLimit--;
            }

            $process->update([
                'processed_rows' => $processedRows,
                'success_rows' => $processedRows,
            ]);

            /*
            | Advance by the complete API batch consumed in the remote sequence.
            */
            $offset += count($rows);

            if (count($rows) < $batchSize) {
                break;
            }
        }
    }

    private function exportSelectedWorkassistCandidates(
        $handle,
        CandidateFileProcess $process,
        int &$processedRows,
        int &$remainingLimit,
        array $selectedCandidateIds
    ): void {
        $url = rtrim(
            env(
                'WORKASSIST_API_URL',
                'https://dev-api.workassist.tech'
            ),
            '/'
        ) . '/api/v1/ats/job-seekers-preview';

        foreach ($selectedCandidateIds as $candidateId) {
            if ($remainingLimit <= 0) {
                break;
            }

            $response = Http::timeout(120)
                ->connectTimeout(15)
                ->retry(2, 1000)
                ->withHeaders([
                    'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
                    'Accept' => 'application/json',
                ])
                ->post($url, [
                    'job_seeker_id' => (int) $candidateId,
                    'candidate_source' => 'workassist_candidate',
                ]);

            if (! $response->successful()) {
                Log::warning(
                    'Selected Workassist candidate export skipped.',
                    [
                        'candidate_id' => $candidateId,
                        'http_status' => $response->status(),
                    ]
                );

                continue;
            }

            $candidate = data_get(
                $response->json(),
                'data'
            );

            if (
                ! is_array($candidate) ||
                (int) data_get($candidate, 'id') !== (int) $candidateId
            ) {
                Log::warning(
                    'Selected Workassist candidate response mismatch.',
                    [
                        'requested_candidate_id' => $candidateId,
                        'returned_candidate_id' => data_get($candidate, 'id'),
                    ]
                );

                continue;
            }

            $this->writeWorkassistCandidateRow(
                $handle,
                $candidate
            );

            $processedRows++;
            $remainingLimit--;

            $process->update([
                'processed_rows' => $processedRows,
                'success_rows' => $processedRows,
            ]);
        }
    }

    private function writeWorkassistCandidateRow(
        $handle,
        array $candidate
    ): void {
        $header = data_get($candidate, 'header', []);
        $professional = data_get(
            $candidate,
            'professional_details',
            []
        );

        $stage = data_get(
            $candidate,
            'stage',
            data_get(
                $candidate,
                'pipeline.current_mapping.current_stage',
                []
            )
        );

        $owner = data_get(
            $candidate,
            'owner',
            data_get(
                $candidate,
                'candidate_information.owner',
                []
            )
        );

        $pipeline = data_get(
            $candidate,
            'pipeline_details',
            data_get(
                $candidate,
                'pipeline.current_mapping.pipeline',
                []
            )
        );

        $skills = data_get(
            $candidate,
            'skills',
            data_get(
                $professional,
                'key_skills',
                data_get($header, 'key_skills', [])
            )
        );

        $currentCtc = data_get(
            $candidate,
            'current_ctc',
            data_get(
                $professional,
                'current_ctc.display_value'
            )
        );

        $expectedCtc = data_get(
            $candidate,
            'expected_ctc',
            data_get(
                $professional,
                'expected_ctc.display_value'
            )
        );

        $experience = data_get(
            $candidate,
            'experience',
            data_get(
                $professional,
                'total_experience.display_value',
                data_get(
                    $header,
                    'total_experience.display_value'
                )
            )
        );

        $location = data_get(
            $candidate,
            'location',
            data_get(
                $header,
                'location.display_value'
            )
        );

        $noticePeriod = data_get(
            $candidate,
            'notice_period',
            data_get(
                $professional,
                'notice_period.display_value',
                data_get(
                    $header,
                    'notice_period.display_value'
                )
            )
        );

        fputcsv($handle, [
            data_get($candidate, 'id'),
            'workassist_candidate',
            0,
            1,
            data_get($candidate, 'name')
                ?? data_get($candidate, 'full_name')
                ?? data_get($header, 'full_name'),
            data_get($candidate, 'email')
                ?? data_get($header, 'email'),
            data_get($candidate, 'mobile_number')
                ?? data_get($header, 'mobile_number'),
            data_get($candidate, 'profile_image')
                ?? data_get($header, 'profile_image_url'),
            data_get($candidate, 'current_job_title')
                ?? data_get($professional, 'current_job_title')
                ?? data_get($header, 'current_job_title'),
            data_get($candidate, 'current_company')
                ?? data_get($professional, 'current_company')
                ?? data_get($header, 'current_company'),
            $experience,
            $location,
            data_get($candidate, 'work_mode')
                ?? data_get($professional, 'work_mode'),
            collect($skills)->filter()->implode(', '),
            $currentCtc,
            $expectedCtc,
            $noticePeriod,
            data_get(
                $candidate,
                'source',
                data_get(
                    $candidate,
                    'candidate_information.source.label',
                    'Workassist'
                )
            ),
            data_get(
                $candidate,
                'job_source',
                data_get(
                    $candidate,
                    'pipeline.current_mapping.aligned_job.job_source'
                )
            ),
            data_get(
                $candidate,
                'job_id',
                data_get(
                    $candidate,
                    'pipeline.current_mapping.aligned_job.job_id'
                )
            ),
            data_get(
                $candidate,
                'external_job_id',
                data_get(
                    $candidate,
                    'pipeline.current_mapping.aligned_job.external_job_id'
                )
            ),
            data_get($pipeline, 'pipeline_id')
                ?? data_get($pipeline, 'id'),
            data_get($pipeline, 'pipeline_name')
                ?? data_get($pipeline, 'name'),
            data_get($stage, 'id'),
            data_get($stage, 'name'),
            data_get($stage, 'short_code'),
            data_get($owner, 'id'),
            data_get($owner, 'name', 'Workassist'),
            data_get($owner, 'email'),
            data_get($candidate, 'status')
                ?? data_get($header, 'status.code'),
            data_get($candidate, 'updated_at'),
        ]);
    }

    private function extractWorkassistRows(
        array $json
    ): array {
        $data = data_get(
            $json,
            'data.job_seekers.data'
        );

        if (is_null($data)) {
            $data = data_get(
                $json,
                'data.candidates.data'
            );
        }

        if (is_null($data)) {
            $data = data_get(
                $json,
                'data.data'
            );
        }

        if (is_null($data)) {
            $data = data_get(
                $json,
                'data.job_seekers'
            );
        }

        if (is_null($data)) {
            $data = data_get(
                $json,
                'data'
            );
        }

        if (! is_array($data)) {
            return [];
        }

        if (
            isset($data['data']) &&
            is_array($data['data'])
        ) {
            $data = $data['data'];
        }

        return array_values(
            array_filter(
                $data,
                fn ($row) => is_array($row)
            )
        );
    }

    private function normalizeCandidateSource(
        ?string $candidateSource
    ): string {
        if (empty($candidateSource)) {
            return 'all';
        }

        return match ($candidateSource) {
            'ats_registered' => 'ats_candidate',
            'workassist_registered' => 'workassist_candidate',
            default => $candidateSource,
        };
    }

    private function applyAtsCandidateFilters(
        Builder $query
    ): void {
        $filters = $this->filters;

        if (! empty($filters['search'])) {
            $search = trim($filters['search']);

            $query->where(function ($q) use ($search) {
                $q->where(
                    'full_name',
                    'like',
                    "%{$search}%"
                )
                    ->orWhere(
                        'email',
                        'like',
                        "%{$search}%"
                    )
                    ->orWhere(
                        'mobile_number',
                        'like',
                        "%{$search}%"
                    )
                    ->orWhere(
                        'current_location',
                        'like',
                        "%{$search}%"
                    )
                    ->orWhereHas(
                        'professionalDetail',
                        function ($p) use ($search) {
                            $p->where(
                                'current_job_title',
                                'like',
                                "%{$search}%"
                            )
                                ->orWhere(
                                    'current_company',
                                    'like',
                                    "%{$search}%"
                                )
                                ->orWhere(
                                    'highest_education',
                                    'like',
                                    "%{$search}%"
                                );
                        }
                    )
                    ->orWhereHas(
                        'skills',
                        fn ($s) =>
                            $s->where(
                                'skill_name',
                                'like',
                                "%{$search}%"
                            )
                    )
                    ->orWhereHas(
                        'tags',
                        fn ($t) =>
                            $t->where(
                                'tag_name',
                                'like',
                                "%{$search}%"
                            )
                    );
            });
        }

        if (! empty($filters['name'])) {
            $query->where(
                'full_name',
                'like',
                '%' . trim($filters['name']) . '%'
            );
        }

        if (! empty($filters['location'])) {
            $query->where(
                'current_location',
                'like',
                '%' . trim($filters['location']) . '%'
            );
        }

        if (! empty($filters['gender'])) {
            $query->where(
                'gender',
                $filters['gender']
            );
        }

        foreach (
            [
                'nationality',
                'marital_status',
                'work_mode',
            ] as $column
        ) {
            if (
                isset($filters[$column]) &&
                Schema::hasColumn(
                    'ats_candidates',
                    $column
                )
            ) {
                $query->where(
                    $column,
                    $filters[$column]
                );
            }
        }

        if (
            isset($filters['industry_id']) &&
            Schema::hasColumn(
                'ats_candidate_professional_details',
                'industry_id'
            )
        ) {
            $query->whereHas(
                'professionalDetail',
                fn ($p) =>
                    $p->where(
                        'industry_id',
                        $filters['industry_id']
                    )
            );
        }

        if (
            ! empty($filters['industry']) &&
            Schema::hasColumn(
                'ats_candidate_professional_details',
                'industry'
            )
        ) {
            $query->whereHas(
                'professionalDetail',
                fn ($p) =>
                    $p->where(
                        'industry',
                        'like',
                        '%' .
                        trim($filters['industry']) .
                        '%'
                    )
            );
        }

        if (
            isset($filters['functional_area_id']) &&
            Schema::hasColumn(
                'ats_candidate_professional_details',
                'functional_area_id'
            )
        ) {
            $query->whereHas(
                'professionalDetail',
                fn ($p) =>
                    $p->where(
                        'functional_area_id',
                        $filters['functional_area_id']
                    )
            );
        }

        if (
            ! empty($filters['functional_area']) &&
            Schema::hasColumn(
                'ats_candidate_professional_details',
                'functional_area'
            )
        ) {
            $query->whereHas(
                'professionalDetail',
                fn ($p) =>
                    $p->where(
                        'functional_area',
                        'like',
                        '%' .
                        trim($filters['functional_area']) .
                        '%'
                    )
            );
        }

        if (! empty($filters['experience'])) {
            if ($filters['experience'] === 'fresher') {
                $query->where(function ($q) {
                    $q->whereIn(
                        'current_job_status',
                        [
                            'Fresher',
                            'fresher',
                        ]
                    )->orWhereHas(
                        'professionalDetail',
                        function ($p) {
                            $p->whereNull(
                                'total_experience'
                            )
                                ->orWhere(
                                    'total_experience',
                                    0
                                )
                                ->orWhere(
                                    'total_experience',
                                    '0'
                                )
                                ->orWhere(
                                    'total_experience',
                                    '0 Years'
                                );
                        }
                    );
                });
            }

            if ($filters['experience'] === 'experienced') {
                $query->where(function ($q) {
                    $q->whereIn(
                        'current_job_status',
                        [
                            'Experienced',
                            'experienced',
                        ]
                    )->orWhereHas(
                        'professionalDetail',
                        function ($p) {
                            $p->whereRaw(
                                "CAST(REPLACE(REPLACE(REPLACE(total_experience, ' Years', ''), ' Year', ''), ' Months', '') AS DECIMAL(10,2)) > 0"
                            );
                        }
                    );
                });
            }
        }

        if (
            isset($filters['experience_year']) ||
            isset($filters['experience_month'])
        ) {
            $year = (int) (
                $filters['experience_year'] ?? 0
            );

            $month = (int) (
                $filters['experience_month'] ?? 0
            );

            $requiredYears =
                $year + ($month / 12);

            if ($requiredYears > 0) {
                $query->whereHas(
                    'professionalDetail',
                    fn ($q) =>
                        $q->whereRaw(
                            "CAST(REPLACE(REPLACE(REPLACE(total_experience, ' Years', ''), ' Year', ''), ' Months', '') AS DECIMAL(10,2)) >= ?",
                            [$requiredYears]
                        )
                );
            }
        }

        if (! empty($filters['notice_period'])) {
            $query->where(
                'notice_period',
                'like',
                '%' .
                trim($filters['notice_period']) .
                '%'
            );
        }

        if (isset($filters['current_ctc_min'])) {
            $query->where(
                'current_ctc',
                '>=',
                $filters['current_ctc_min']
            );
        }

        if (isset($filters['current_ctc_max'])) {
            $query->where(
                'current_ctc',
                '<=',
                $filters['current_ctc_max']
            );
        }

        if (isset($filters['expected_ctc_min'])) {
            $query->whereHas(
                'professionalDetail',
                fn ($p) =>
                    $p->where(
                        'expected_ctc',
                        '>=',
                        $filters['expected_ctc_min']
                    )
            );
        }

        if (isset($filters['expected_ctc_max'])) {
            $query->whereHas(
                'professionalDetail',
                fn ($p) =>
                    $p->where(
                        'expected_ctc',
                        '<=',
                        $filters['expected_ctc_max']
                    )
            );
        }

        if (! empty($filters['source'])) {
            $query->where(
                'source',
                $filters['source']
            );
        }

        if (! empty($filters['added_by'])) {
            $query->where(
                'created_by',
                $filters['added_by']
            );
        }

        if (! empty($filters['owner'])) {
            $query->where(
                'created_by',
                $filters['owner']
            );
        }

        if (! empty($filters['status'])) {
            $query->where(
                'status',
                $filters['status']
            );
        }

        if (! empty($filters['email'])) {
            $query->where(
                'email',
                'like',
                '%' . trim($filters['email']) . '%'
            );
        }

        if (! empty($filters['from_date'])) {
            $query->whereDate(
                'created_at',
                '>=',
                $filters['from_date']
            );
        }

        if (! empty($filters['to_date'])) {
            $query->whereDate(
                'created_at',
                '<=',
                $filters['to_date']
            );
        }

        if (! empty($filters['updated_from_date'])) {
            $query->whereDate(
                'updated_at',
                '>=',
                $filters['updated_from_date']
            );
        }

        if (! empty($filters['updated_to_date'])) {
            $query->whereDate(
                'updated_at',
                '<=',
                $filters['updated_to_date']
            );
        }
    }

    private function applyAtsPipelineFilters(
        Builder $query,
        string $jobSource,
        $pipelineStageId
    ): void {
        if (
            $jobSource === 'all' &&
            empty($this->filters['job_id']) &&
            empty($this->filters['pipeline_id']) &&
            empty($pipelineStageId)
        ) {
            return;
        }

        $query->whereHas(
            'pipelineMappings',
            function ($q) use (
                $jobSource,
                $pipelineStageId
            ) {
                $q->where('status', 'active')
                    ->whereIn(
                        'candidate_source',
                        [
                            'ats_candidate',
                            'ats_registered',
                        ]
                    )
                    ->when(
                        $jobSource !== 'all',
                        fn ($sub) =>
                            $sub->where(
                                'job_source',
                                $jobSource
                            )
                    )
                    ->when(
                        ! empty($this->filters['job_id']),
                        function ($sub) use ($jobSource) {
                            $jobId =
                                $this->filters['job_id'];

                            $sub->where(
                                function ($jobFilter) use (
                                    $jobSource,
                                    $jobId
                                ) {
                                    if (
                                        $jobSource ===
                                        'workassist_job'
                                    ) {
                                        $jobFilter->where(
                                            'external_job_id',
                                            $jobId
                                        );
                                    } elseif (
                                        $jobSource === 'all'
                                    ) {
                                        $jobFilter
                                            ->where(
                                                'job_id',
                                                $jobId
                                            )
                                            ->orWhere(
                                                'external_job_id',
                                                $jobId
                                            );
                                    } else {
                                        $jobFilter->where(
                                            'job_id',
                                            $jobId
                                        );
                                    }
                                }
                            );
                        }
                    )
                    ->when(
                        ! empty($this->filters['pipeline_id']),
                        fn ($sub) =>
                            $sub->where(
                                'pipeline_id',
                                $this->filters['pipeline_id']
                            )
                    )
                    ->when(
                        ! empty($pipelineStageId),
                        fn ($sub) =>
                            $sub->where(
                                'pipeline_stage_id',
                                $pipelineStageId
                            )
                    );
            }
        );
    }

    private function applyAtsSorting(
        Builder $query
    ): void {
        $sortBy =
            $this->filters['sort_by']
            ?? 'oldest_added';

        if ($sortBy === 'recently_added') {
            $sortBy = 'new_to_old';
        }

        if ($sortBy === 'oldest_added') {
            $sortBy = 'old_to_new';
        }

        match ($sortBy) {
            'old_to_new' =>
                $query->orderBy('id', 'asc'),
            'a_to_z' =>
                $query
                    ->orderBy('full_name', 'asc')
                    ->orderBy('id', 'asc'),
            'z_to_a' =>
                $query
                    ->orderBy('full_name', 'desc')
                    ->orderBy('id', 'desc'),
            default =>
                $query->orderBy('id', 'desc'),
        };
    }

    private function workassistPayload(
        int $perPage,
        int $offset,
        string $jobSource,
        $pipelineStageId
    ): array {
        $sortBy =
            $this->filters['sort_by']
            ?? 'oldest_added';

        if ($sortBy === 'new_to_old') {
            $sortBy = 'recently_added';
        }

        if ($sortBy === 'old_to_new') {
            $sortBy = 'oldest_added';
        }

        $payload = [
            'search' =>
                $this->filters['search'] ?? null,
            'name' =>
                $this->filters['name'] ?? null,
            'status' =>
                $this->filters['status'] ?? null,
            'location' =>
                $this->filters['location'] ?? null,
            'gender' =>
                $this->filters['gender'] ?? null,
            'nationality' =>
                $this->filters['nationality'] ?? null,
            'marital_status' =>
                $this->filters['marital_status'] ?? null,
            'industry' =>
                $this->filters['industry'] ?? null,
            'industry_id' =>
                $this->filters['industry_id'] ?? null,
            'functional_area' =>
                $this->filters['functional_area'] ?? null,
            'functional_area_id' =>
                $this->filters['functional_area_id'] ?? null,
            'work_mode' =>
                $this->filters['work_mode'] ?? null,
            'experience' =>
                $this->filters['experience'] ?? null,
            'experience_year' =>
                $this->filters['experience_year'] ?? null,
            'experience_month' =>
                $this->filters['experience_month'] ?? null,
            'notice_period' =>
                $this->filters['notice_period'] ?? null,
            'current_ctc_min' =>
                $this->filters['current_ctc_min'] ?? null,
            'current_ctc_max' =>
                $this->filters['current_ctc_max'] ?? null,
            'expected_ctc_min' =>
                $this->filters['expected_ctc_min'] ?? null,
            'expected_ctc_max' =>
                $this->filters['expected_ctc_max'] ?? null,
            'sort_by' => $sortBy,
            'from_date' =>
                $this->filters['from_date'] ?? null,
            'to_date' =>
                $this->filters['to_date'] ?? null,
            'updated_from_date' =>
                $this->filters['updated_from_date'] ?? null,
            'updated_to_date' =>
                $this->filters['updated_to_date'] ?? null,
            'email' =>
                $this->filters['email'] ?? null,

            'per_page' => $perPage,
            'offset' => $offset,
            'page' =>
                (int) floor(
                    $offset / max($perPage, 1)
                ) + 1,
        ];

        if ($jobSource !== 'all') {
            $payload['job_source'] = $jobSource;
        }

        if (! empty($this->filters['candidate_ids'])) {
            $payload['candidate_ids'] = collect(
                $this->filters['candidate_ids']
            )
                ->filter(fn ($id) => is_numeric($id))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->toArray();
        }

        if (! empty($this->filters['job_id'])) {
            $payload['job_id'] =
                $this->filters['job_id'];
        }

        if (! empty($this->filters['pipeline_id'])) {
            $payload['pipeline_id'] =
                $this->filters['pipeline_id'];
        }

        if (! empty($pipelineStageId)) {
            $payload['pipeline_stage_id'] =
                $pipelineStageId;

            $payload['stage_id'] =
                $pipelineStageId;
        }

        return collect($payload)
            ->reject(
                fn ($value) =>
                    is_null($value) ||
                    $value === '' ||
                    $value === 'all'
            )
            ->toArray();
    }

    private function formatCtc(
        $amount,
        $currency = 'INR',
        $unit = 'LPA'
    ): ?string {
        if (
            $amount === null ||
            $amount === ''
        ) {
            return null;
        }

        $formattedAmount = rtrim(
            rtrim(
                number_format(
                    (float) $amount,
                    2,
                    '.',
                    ''
                ),
                '0'
            ),
            '.'
        );

        $symbol = match (
            strtoupper(
                (string) ($currency ?: 'INR')
            )
        ) {
            'INR' => '₹',
            'USD' => '$',
            'EUR' => '€',
            default =>
                strtoupper((string) $currency) . ' ',
        };

        return trim(
            $symbol .
            $formattedAmount .
            ' ' .
            ($unit ?: 'LPA')
        );
    }

    public function failed(
        Throwable $exception
    ): void {
        CandidateFileProcess::where(
            'id',
            $this->processId
        )->update([
            'status' => 'failed',

            /*
            | Release daily quota reservation.
            */
            'requested_rows' => 0,
            'end_offset' => $this->startOffset,

            'failure_message' =>
                $exception->getMessage(),
            'completed_at' => now(),
        ]);

        Log::error(
            'Candidate export job failed.',
            [
                'process_id' => $this->processId,
                'message' => $exception->getMessage(),
                'line' => $exception->getLine(),
                'file' => $exception->getFile(),
            ]
        );
    }
}
