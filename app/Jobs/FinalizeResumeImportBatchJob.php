<?php

namespace App\Jobs;

use App\Models\Candidates\ResumeImportBatch;
use App\Models\Candidates\ResumeImportItem;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class FinalizeResumeImportBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 1800;

    public function __construct(public int $batchId)
    {
        $this->onQueue('resume-save');
    }

    public function handle(): void
    {
        $batch = ResumeImportBatch::query()->find($this->batchId);

        if (! $batch || in_array($batch->status, ['completed', 'discarded'], true)) {
            return;
        }

        $counts = ResumeImportItem::query()
            ->where('batch_id', $this->batchId)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(parse_status = 'saved') as saved_count")
            ->selectRaw("SUM(classification = 'new' AND parse_status = 'ready') as ready_count")
            ->selectRaw("SUM(classification = 'needs_attention' AND parse_status = 'ready') as needs_attention_count")
            ->selectRaw("SUM(parse_status = 'error') as error_count")
            ->selectRaw("SUM(classification = 'existing') as existing_count")
            ->selectRaw("SUM(classification = 'duplicate') as duplicate_count")
            ->selectRaw("SUM(parse_status = 'skipped') as skipped_count")
            ->first();

        // Never finalize while a saveable candidate is still pending.
        // A pending ready item may be waiting for another save chunk.
        $pendingSaveCount = ResumeImportItem::query()
            ->where('batch_id', $this->batchId)
            ->whereIn('classification', ['new', 'existing'])
            ->where('parse_status', 'ready')
            ->count();

        if ($pendingSaveCount > 0) {
            Log::warning('Resume import finalization deferred: ready candidates remain.', [
                'batch_id' => $this->batchId,
                'pending_count' => $pendingSaveCount,
            ]);
            return;
        }

        $totalItems = (int) ($counts->total ?? 0);
        $savedItems = (int) ($counts->saved_count ?? 0);
        $readyItems = (int) ($counts->ready_count ?? 0);
        $needsAttentionItems = (int) ($counts->needs_attention_count ?? 0);
        $errorItems = (int) ($counts->error_count ?? 0);
        $existingItems = (int) ($counts->existing_count ?? 0);
        $duplicateItems = (int) ($counts->duplicate_count ?? 0);
        $skippedItems = (int) ($counts->skipped_count ?? 0);

        /*
         * The save queue has finished before this finalizer runs.
         * Unreviewed and unsaved items are discarded from this import;
         * never return a saving batch to parsed after saving.
         */
        ResumeImportItem::query()
            ->where('batch_id', $this->batchId)
            ->where(function ($query) {
                $query->where('classification', 'needs_attention')
                    ->orWhere('parse_status', 'skipped');
            })
            ->orderBy('id')
            ->chunkById(250, function ($items) {
                $filePaths = $items->pluck('stored_file_path')
                    ->filter(fn ($path) => is_string($path) && $path !== '')
                    ->values()->all();

                if ($filePaths !== []) {
                    Storage::disk('public')->delete($filePaths);
                }

                ResumeImportItem::query()
                    ->whereIn('id', $items->pluck('id')->all())
                    ->delete();
            });

        $batch->update([
            'status' => 'completed',
            'total_resumes' => $totalItems,
            'processed_resumes' => $totalItems,
            'saved_resumes' => $savedItems,
            'ready_resumes' => $readyItems,
            'error_resumes' => $errorItems,
            'existing_resumes' => $existingItems,
            'duplicate_resumes' => $duplicateItems,
            'skipped_resumes' => $skippedItems,
            'save_completed_at' => now(),
            'failure_message' => null,
        ]);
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

        Log::error('Resume import finalization failed.', [
            'batch_id' => $this->batchId,
            'message' => $e->getMessage(),
        ]);
    }
}
