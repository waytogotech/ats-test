<?php

namespace App\Jobs;

use App\Models\Candidates\ResumeImportBatch;
use App\Models\Candidates\ResumeImportItem;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Throwable;

class SaveResumeImportParallelBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 600;

    public function __construct(
        public int $batchId,
        public array $itemIds = []
    ) {
        $this->onQueue('resume-save');
    }

    public function handle(): void
    {
        $batch = ResumeImportBatch::query()->findOrFail($this->batchId);

        // Never restart a completed or discarded import.
        if (in_array($batch->status, ['completed', 'discarded'], true)) {
            return;
        }

        $query = ResumeImportItem::query()
            ->where('batch_id', $batch->id)
            ->whereIn('classification', ['new', 'existing'])
            ->where('parse_status', 'ready');

        if ($this->itemIds !== []) {
            $query->whereIn('id', $this->itemIds);
        }

        $ids = $query->orderBy('id')->pluck('id');

        if ($ids->isEmpty()) {
            // Already saved items must not force an import back to 'parsed'.
            FinalizeResumeImportBatchJob::dispatch($batch->id)
                ->onQueue('resume-save');
            return;
        }

        $batch->update([
            'status' => 'saving',
            'save_started_at' => $batch->save_started_at ?? now(),
            'save_completed_at' => null,
            'failure_message' => null,
        ]);

        $jobs = $ids->chunk(50)
            ->map(fn ($chunk) => new SaveResumeImportChunkJob(
                $batch->id,
                $chunk->values()->all()
            ))
            ->values()->all();

        $batchId = $batch->id;

        Bus::batch($jobs)
            ->name('resume-save-' . $batchId)
            ->onConnection('database')
            ->onQueue('resume-save')
            ->allowFailures()
            ->finally(function (Batch $laravelBatch) use ($batchId) {
                // Queue explicitly; the finalizer must run on the save worker.
                FinalizeResumeImportBatchJob::dispatch($batchId)
                    ->onQueue('resume-save')
                    ;
            })
            ->dispatch();
    }

    public function failed(Throwable $e): void
    {
        ResumeImportBatch::query()
            ->whereKey($this->batchId)
            ->whereNotIn('status', ['completed', 'discarded'])
            ->update([
                'status' => 'failed',
                'failure_message' => $e->getMessage(),
                'save_completed_at' => now(),
            ]);

        Log::error('Parallel resume batch orchestration failed.', [
            'batch_id' => $this->batchId,
            'message' => $e->getMessage(),
        ]);
    }
}
