<?php

namespace App\Services;

use App\Models\Candidates\AtsCandidateActivity;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Pipeline\PipelineStage;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class CandidateActivityLogger
{
    private const ACTIVITY_TIMEZONE = 'Asia/Kolkata';

    public static function log(
        CandidatePipelineMapping $mapping,
        string $activityType,
        string $title,
        ?string $description = null,
        array $options = []
    ): AtsCandidateActivity {
        $mapping->loadMissing('pipeline');

        /*
        |--------------------------------------------------------------------------
        | Activity time
        |--------------------------------------------------------------------------
        |
        | occurred_at explicitly pass hua ho to wahi use hoga and Asia/Kolkata
        | timezone me normalize hoga.
        |
        | Otherwise current India time (Asia/Kolkata) save hoga.
        |
        | Example:
        | India current time = 2026-08-13 13:58:20
        | occurred_at        = 2026-08-13 13:58:20
        |
        | created_at aur updated_at Laravel automatically save karega because
        | the model uses timestamps by default.
        |
        */
        $occurredAt = self::resolveOccurredAt(
            $options['occurred_at'] ?? null
        );

        return AtsCandidateActivity::create([
            'organization_id' =>
                $mapping->pipeline?->organization_id,

            'candidate_pipeline_mapping_id' =>
                $mapping->id,

            'candidate_id' =>
                $mapping->candidate_id,

            'candidate_source' =>
                $mapping->candidate_source,

            'external_candidate_id' =>
                $mapping->external_candidate_id,

            'job_id' =>
                $mapping->job_id,

            'job_source' =>
                $mapping->job_source,

            'external_job_id' =>
                $mapping->external_job_id,

            'pipeline_id' =>
                $mapping->pipeline_id,

            'pipeline_stage_id' =>
                $options['pipeline_stage_id']
                ?? $mapping->pipeline_stage_id,

            'from_stage_id' =>
                $options['from_stage_id']
                ?? null,

            'to_stage_id' =>
                $options['to_stage_id']
                ?? null,

            'activity_type' =>
                $activityType,

            'title' =>
                $title,

            'description' =>
                $description,

            'subject_type' =>
                $options['subject_type']
                ?? null,

            'subject_id' =>
                $options['subject_id']
                ?? null,

            'metadata' =>
                $options['metadata']
                ?? null,

            'actor_id' =>
                $options['actor_id']
                ?? auth()->id(),

            'occurred_at' =>
                $occurredAt,
        ]);
    }

    public static function stageName(
        ?int $stageId
    ): ?string {
        if (! $stageId) {
            return null;
        }

        return PipelineStage::query()
            ->whereKey($stageId)
            ->value('name');
    }

    private static function resolveOccurredAt(
        mixed $occurredAt
    ): CarbonInterface {
        if ($occurredAt instanceof CarbonInterface) {
            return Carbon::parse(
                $occurredAt->format('Y-m-d H:i:s'),
                self::ACTIVITY_TIMEZONE
            );
        }

        if (! empty($occurredAt)) {
            return Carbon::parse(
                $occurredAt,
                self::ACTIVITY_TIMEZONE
            );
        }

        return Carbon::now(
            self::ACTIVITY_TIMEZONE
        );
    }
}
