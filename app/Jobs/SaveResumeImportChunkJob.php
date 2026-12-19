<?php

namespace App\Jobs;

use App\Models\Candidates\ResumeImportBatch;
use App\Models\Candidates\ResumeImportItem;
use App\Services\Candidates\ResumeCandidateSaveService;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class SaveResumeImportChunkJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 1800;

    public function __construct(public int $resumeBatchId, public array $itemIds)
    {
        $this->onQueue('resume-save');
    }

    public function handle(ResumeCandidateSaveService $saveService): void
    {
        $batch = ResumeImportBatch::query()->find($this->resumeBatchId);

        if (! $batch || in_array($batch->status, ['completed', 'discarded', 'failed'], true)
            || Cache::get('resume-import-cancelled:' . $this->resumeBatchId)) {
            return;
        }

        $items = ResumeImportItem::query()
            ->select([
                'id', 'batch_id', 'parsed_data', 'original_file_name',
                'stored_file_path', 'file_type', 'file_size', 'accuracy_matched',
                'parse_status', 'classification',
            ])
            ->where('batch_id', $batch->id)
            ->whereIn('id', $this->itemIds)
            ->whereIn('classification', ['new', 'existing'])
            ->where('parse_status', 'ready')
            ->orderBy('id')
            ->get();

        foreach ($items as $item) {
            if (Cache::get('resume-import-cancelled:' . $this->resumeBatchId)
                || ! ResumeImportBatch::query()->whereKey($this->resumeBatchId)
                    ->whereNotIn('status', ['completed', 'discarded', 'failed'])->exists()) {
                return;
            }

            try {
    $resumePath = trim((string) $item->stored_file_path);

    if ($resumePath === '') {
        throw new \RuntimeException(
            'Resume is required.'
        );
    }

    if (! Storage::disk('public')->exists($resumePath)) {
        throw new \RuntimeException(
            'Resume file not found in storage.'
        );
    }

    $extension = strtolower(
        pathinfo(
            $item->original_file_name,
            PATHINFO_EXTENSION
        )
    );

    if (! in_array($extension, ['pdf', 'doc', 'docx'], true)) {
        throw new \RuntimeException(
            'Resume must be a PDF, DOC or DOCX file.'
        );
    }

    $fileSize = Storage::disk('public')->size($resumePath);

    if ($fileSize <= 0) {
        throw new \RuntimeException(
            'Resume file is empty.'
        );
    }

    if ($fileSize > 5120 * 1024) {
        throw new \RuntimeException(
            'Resume file size must not exceed 5 MB.'
        );
    }

    $saveService->save($batch, $item);

} catch (Throwable $e) {
                $item->update([
                    'parse_status' => 'error',
                    'classification' => 'error',
                    'existing_candidate_id' => null,
                    'duplicate_item_id' => null,
                    'error_message' => $e->getMessage(),
                ]);

                Log::error('Bulk resume parallel item save failed.', [
                    'batch_id' => $batch->id,
                    'item_id' => $item->id,
                    'message' => $e->getMessage(),
                    'line' => $e->getLine(),
                    'file' => $e->getFile(),
                ]);
            }
        }
    }
}
