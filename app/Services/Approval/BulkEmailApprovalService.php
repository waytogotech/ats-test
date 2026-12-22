<?php

namespace App\Services\Approval;

use App\Models\Approval\AtsEmailApprovalBatch;
use App\Models\Approval\AtsEmailApprovalBatchItem;
use App\Models\Approval\AtsEmailApprovalBatchRecipient;
use App\Models\Approval\AtsEmailApprovalBatchResponse;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Pipeline\PipelineStage;
use App\Services\AuditLogService;
use App\Services\CandidateActivityLogger;
use App\Services\CandidateApplicationService;
use App\Services\Pipeline\CandidateRecruitmentStatusService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BulkEmailApprovalService
{
    public function submitEmailResponse(
        string $token,
        int $itemId,
        string $status,
        ?string $remarks = null
    ): AtsEmailApprovalBatchItem {
        if (! in_array($status, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages([
                'status' => 'Invalid approval response.',
            ]);
        }

        if ($status === 'rejected' && trim((string) $remarks) === '') {
            throw ValidationException::withMessages([
                'remarks' => 'Remarks are required for rejection.',
            ]);
        }

        return DB::transaction(function () use ($token, $itemId, $status, $remarks) {
            $tokenHash = hash('sha256', $token);
            $recipientReference = AtsEmailApprovalBatchRecipient::query()
                ->where('approval_token_hash', $tokenHash)
                ->firstOrFail();

            $batch = AtsEmailApprovalBatch::query()
                ->lockForUpdate()->findOrFail($recipientReference->batch_id);

            $recipient = AtsEmailApprovalBatchRecipient::query()
                ->where('batch_id', $batch->id)
                ->where('approval_token_hash', $tokenHash)
                ->lockForUpdate()->firstOrFail();

            if (! $recipient->token_expires_at || now()->greaterThanOrEqualTo($recipient->token_expires_at)) {
                throw ValidationException::withMessages([
                    'token' => 'Email approval link has expired.',
                ]);
            }

            if (in_array($batch->status, ['skipped', 'expired'], true)) {
                throw ValidationException::withMessages([
                    'batch' => 'This approval is no longer available.',
                ]);
            }

            $item = AtsEmailApprovalBatchItem::query()
                ->where('batch_id', $batch->id)->whereKey($itemId)
                ->lockForUpdate()->firstOrFail();

            if (in_array($item->status, ['skipped', 'expired'], true)) {
                throw ValidationException::withMessages([
                    'candidate' => 'This approval is no longer available.',
                ]);
            }

            $previousStatus = $item->status;
            $mapping = CandidatePipelineMapping::query()
                ->whereKey($item->candidate_pipeline_mapping_id)
                ->where('pipeline_id', $batch->pipeline_id)
                ->whereHas('pipeline', function ($query) use ($batch) {
                    $query->where('organization_id', $batch->organization_id);
                })->lockForUpdate()->firstOrFail();

            if (in_array($previousStatus, ['pending', 'in_progress'], true)) {
                if ($mapping->status !== 'active' || $mapping->is_process_completed
                    || (int) $mapping->pipeline_stage_id !== (int) $batch->pipeline_stage_id) {
                    throw ValidationException::withMessages([
                        'candidate' => 'Email approval stage is no longer active.',
                    ]);
                }

                $approvalStage = PipelineStage::query()
                    ->where('pipeline_id', $batch->pipeline_id)
                    ->where('status', 'active')->where('requires_email_approval', true)
                    ->find($batch->pipeline_stage_id);

                if (! $approvalStage) {
                    throw ValidationException::withMessages([
                        'pipeline_stage_id' => 'Invalid email approval stage.',
                    ]);
                }
            }

            $response = AtsEmailApprovalBatchResponse::query()
                ->where('batch_item_id', $item->id)
                ->where('batch_recipient_id', $recipient->id)
                ->lockForUpdate()->firstOrFail();

            if ($response->status !== 'pending') {
                throw ValidationException::withMessages([
                    'status' => 'You have already submitted your response.',
                ]);
            }

            $response->update([
                'status' => $status,
                'remarks' => $remarks,
                'reviewed_at' => now(),
                'response_source' => 'email',
            ]);
            $recipient->update(['last_responded_at' => now()]);

            $counts = AtsEmailApprovalBatchResponse::query()
                ->where('batch_item_id', $item->id)
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')->pluck('total', 'status');

            $approvedCount = (int) ($counts['approved'] ?? 0);
            $rejectedCount = (int) ($counts['rejected'] ?? 0);
            $pendingCount = (int) ($counts['pending'] ?? 0);
            $requiredCount = (int) $batch->required_approval_count;

            if ($requiredCount < 1 || $requiredCount > $approvedCount + $rejectedCount + $pendingCount) {
                throw ValidationException::withMessages([
                    'required_approval_count' => 'Invalid required approval count.',
                ]);
            }

            $item->approved_count = $approvedCount;
            $item->rejected_count = $rejectedCount;
            $item->pending_count = $pendingCount;

            if (! in_array($item->status, ['completed', 'rejected'], true)) {
                if ($approvedCount >= $requiredCount) {
                    $item->status = 'completed';
                    $item->completed_at = now();
                } elseif ($approvedCount + $pendingCount < $requiredCount) {
                    $item->status = 'rejected';
                    $item->completed_at = now();
                } else {
                    $item->status = 'in_progress';
                }
            }

            $item->save();

            if ($previousStatus !== $item->status) {
                if ($item->status === 'completed') {
                    $mapping = CandidateRecruitmentStatusService::updateStatus(
                        $mapping, 'email_approved', null, 'Required email approvals completed.',
                        'bulk_email_approval', (int) $item->id
                    );
                    CandidateRecruitmentStatusService::moveToNextStage(
                        $mapping, (int) $batch->pipeline_stage_id, null,
                        'Required email approvals completed.', 'bulk_email_approval', (int) $item->id
                    );
                } elseif ($item->status === 'rejected') {
                    $this->moveCandidateToRejectionStage($mapping, $batch, $item, $remarks);
                }
            }

            $this->refreshBatchStatus($batch);

            return $item->fresh(['responses.recipient']);
        }, 3);
    }

    protected function moveCandidateToRejectionStage(
        CandidatePipelineMapping $mapping,
        AtsEmailApprovalBatch $batch,
        AtsEmailApprovalBatchItem $item,
        ?string $remarks = null
    ): void {
        $currentStage = $mapping->pipelineStage;
        $rejectionStage = PipelineStage::query()
            ->where('pipeline_id', $mapping->pipeline_id)
            ->where('status', 'active')->where('is_rejection_stage', true)
            ->where('id', '!=', $mapping->pipeline_stage_id)
            ->orderBy('sort_order')->orderBy('id')->first();

        if (! $rejectionStage) {
            throw ValidationException::withMessages([
                'pipeline_stage_id' => 'Active rejection stage not found in this pipeline.',
            ]);
        }

        $remarks = trim((string) $remarks) ?: 'Required email approval count cannot be achieved.';
        $mapping->update([
            'pipeline_stage_id' => $rejectionStage->id,
            'stage' => $rejectionStage->slug ?: $rejectionStage->name,
        ]);
        $mapping = CandidateRecruitmentStatusService::updateStatus(
            $mapping, 'rejected', null, $remarks, 'bulk_email_approval', (int) $item->id
        );
        app(CandidateApplicationService::class)->sync($mapping);

        $data = [
            'batch_id' => (int) $batch->id,
            'batch_item_id' => (int) $item->id,
            'from_stage_id' => (int) $currentStage->id,
            'from_stage_name' => $currentStage->name,
            'to_stage_id' => (int) $rejectionStage->id,
            'to_stage_name' => $rejectionStage->name,
            'recruitment_status' => 'rejected',
            'automatic_movement' => true,
            'remarks' => $remarks,
        ];
        CandidateActivityLogger::log(
            $mapping, 'stage_moved', 'Moved to '.$rejectionStage->name,
            'Required bulk email approval count cannot be achieved.',
            [
                'pipeline_stage_id' => $rejectionStage->id,
                'from_stage_id' => $currentStage->id,
                'to_stage_id' => $rejectionStage->id,
                'subject_type' => 'bulk_email_approval',
                'subject_id' => (int) $item->id,
                'metadata' => $data,
            ]
        );
        AuditLogService::log(
            module: 'candidate_pipeline_mappings',
            entityType: 'candidate_pipeline_mapping',
            entityId: (int) $mapping->id,
            action: 'stage_moved',
            actor: null,
            data: $data,
            organizationId: (int) $batch->organization_id
        );
    }

    protected function refreshBatchStatus(AtsEmailApprovalBatch $batch): void
    {
        $hasUnresolvedItems = $batch->items()
            ->whereIn('status', ['pending', 'in_progress'])->exists();

        if (! $hasUnresolvedItems && $batch->items()->exists()) {
            $batch->update([
                'status' => 'completed',
                'completed_at' => $batch->completed_at ?? now(),
            ]);
        } else {
            $batch->update(['status' => 'in_progress']);
        }
    }
}
