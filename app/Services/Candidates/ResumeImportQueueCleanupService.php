<?php

namespace App\Services\Candidates;

use App\Models\Candidates\ResumeImportBatch;
use App\Models\Candidates\ResumeImportItem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class ResumeImportQueueCleanupService
{
    private const JOB_CLASSES = [
        'ParseResumeImportItemJob', 'SaveResumeImportBatchJob',
        'SaveResumeImportParallelBatchJob', 'SaveResumeImportChunkJob',
        'FinalizeResumeImportBatchJob',
    ];

    // Only remove failed resume-import queue history, never other application failures.
    public function clearFailedQueueHistory(): void
    {
        if (! Schema::hasTable('failed_jobs')) {
            return;
        }
        DB::table('failed_jobs')->orderBy('id')->chunkById(200, function ($rows) {
            $ids = [];
            foreach ($rows as $row) {
                if ($this->isResumeJob((string) ($row->payload ?? ''))) {
                    $ids[] = $row->id;
                }
            }
            if ($ids) {
                DB::table('failed_jobs')->whereIn('id', $ids)->delete();
            }
        });
    }

    public function cleanupPreviousTerminalBatches(int $organizationId, int $userId): void
    {
        ResumeImportBatch::query()
            ->where('organization_id', $organizationId)
            ->where('created_by', $userId)
            ->whereIn('status', ['failed', 'discarded'])
            ->orderBy('id')
            ->chunkById(25, function ($batches) {
                foreach ($batches as $batch) {
                    $this->removeBatch($batch);
                }
            });
    }

    public function removeBatch(ResumeImportBatch $batch): void
    {
        if ($batch->status === 'completed' || $batch->status === 'saving') {
            return;
        }
        $id = (int) $batch->id;
        Cache::put('resume-import-cancelled:' . $id, true, now()->addDay());
        $batch->update(['status' => 'discarded']);
        $itemIds = ResumeImportItem::query()->where('batch_id', $id)->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->deletePendingJobs($id, $itemIds);
        // Keep permanent candidate-resumes paths intact.
        $prefix = 'candidate-resume-imports/' . $batch->organization_id . '/' . $batch->batch_uuid . '/';
        ResumeImportItem::query()->where('batch_id', $id)
            ->select(['id', 'stored_file_path'])->orderBy('id')
            ->chunkById(200, function ($items) use ($prefix) {
                foreach ($items as $item) {
                    $path = (string) ($item->stored_file_path ?? '');
                    if (str_starts_with($path, $prefix)) {
                        Storage::disk('public')->delete($path);
                    }
                }
            });
        DB::transaction(function () use ($batch, $id) {
            ResumeImportItem::query()->where('batch_id', $id)->delete();
            $batch->delete();
        });
        Storage::disk('public')->deleteDirectory(rtrim($prefix, '/'));
        Log::info('Old terminal resume import removed.', ['batch_id' => $id]);
    }

    public function deletePendingJobs(int $batchId, array $itemIds): void
    {
        if (! Schema::hasTable('jobs')) {
            return;
        }
        $itemLookup = array_fill_keys($itemIds, true);
        DB::table('jobs')->whereIn('queue', ['resume-parse', 'resume-save', 'resume-imports'])
            ->whereNull('reserved_at')->orderBy('id')->chunkById(200, function ($rows) use ($batchId, $itemLookup) {
                $deleteIds = [];
                foreach ($rows as $row) {
                    $payload = (string) $row->payload;
                    if (! $this->isResumeJob($payload)) {
                        continue;
                    }
                    $belongs = $this->hasSerializedInteger($payload, 'batchId', $batchId)
                        || $this->hasSerializedInteger($payload, 'resumeBatchId', $batchId);
                    if (! $belongs && str_contains($payload, 'ParseResumeImportItemJob')) {
                        $command = $this->serializedCommand($payload);
                        if (preg_match('/s:6:"itemId";i:(\d+);/', $command, $match)) {
                            $belongs = isset($itemLookup[(int) $match[1]]);
                        }
                    }
                    if ($belongs) {
                        $deleteIds[] = $row->id;
                    }
                }
                if ($deleteIds) {
                    DB::table('jobs')->whereNull('reserved_at')->whereIn('id', $deleteIds)->delete();
                }
            });
    }

    private function hasSerializedInteger(string $payload, string $property, int $value): bool
    {
        // Laravel's PHP serialized command contains the exact property name and integer.
        return preg_match('/s:' . strlen($property) . ':"' . preg_quote($property, '/') . '";i:' . $value . ';/', $this->serializedCommand($payload)) === 1;
    }

    private function serializedCommand(string $payload): string
    {
        $decoded = json_decode($payload, true);
        return is_array($decoded) && is_string($decoded['data']['command'] ?? null)
            ? $decoded['data']['command']
            : $payload;
    }

    private function isResumeJob(string $payload): bool
    {
        foreach (self::JOB_CLASSES as $class) {
            if (str_contains($payload, $class)) {
                return true;
            }
        }
        return false;
    }
}
