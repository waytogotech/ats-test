<?php

namespace App\Console\Commands;

use App\Models\Candidates\CandidatePipelineMapping;
use App\Services\CandidateActivityLogger;
use Illuminate\Console\Command;

class BackfillCandidateActivities extends Command
{
    protected $signature = 'ats:backfill-candidate-activities {--chunk=200}';

    protected $description = 'Create an initial activity entry for existing candidate pipeline mappings that have no activity history.';

    public function handle(): int
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $created = 0;

        CandidatePipelineMapping::with(['pipelineStage', 'pipeline'])
            ->whereDoesntHave('activities')
            ->orderBy('id')
            ->chunkById($chunk, function ($mappings) use (&$created) {
                foreach ($mappings as $mapping) {
                    CandidateActivityLogger::log(
                        $mapping,
                        'candidate_mapped_backfill',
                        'Candidate added to pipeline',
                        'Initial activity created from the existing candidate pipeline mapping.',
                        [
                            'pipeline_stage_id' => $mapping->pipeline_stage_id,
                            'to_stage_id' => $mapping->pipeline_stage_id,
                            'actor_id' => $mapping->created_by,
                            'occurred_at' => $mapping->created_at ?? now(),
                            'metadata' => [
                                'backfilled' => true,
                                'current_stage_name' => $mapping->pipelineStage?->name,
                                'current_stage_slug' => $mapping->pipelineStage?->slug,
                            ],
                        ]
                    );

                    $created++;
                }
            });

        $this->info("Created {$created} initial candidate activity records.");
        $this->warn('Historical stage movements cannot be reconstructed unless they already exist in another audit/history table.');

        return self::SUCCESS;
    }
}
