<?php

namespace App\Services\Approval;

use App\Models\Approval\AtsEmailApprovalBatch;
use App\Models\Approval\AtsEmailApprovalBatchItem;
use App\Models\Approval\AtsEmailApprovalBatchRecipient;
use App\Models\Approval\AtsEmailApprovalBatchResponse;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;
use App\Models\Job\JobBasicDetail;
use App\Models\Pipeline\PipelineStage;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\CandidateActivityLogger;
use App\Services\CandidateApplicationService;
use App\Services\Pipeline\CandidateRecruitmentStatusService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BulkEmailApprovalManualResponseService extends BulkEmailApprovalService
{
    public static function canAct(
        User $actor,
        AtsEmailApprovalBatch $batch,
        ?int $jobCreatorId
    ): bool {

        return (int) $actor->organization_id
            === (int) $batch->organization_id

            && AtsJobInternalRecruiterResponsibility::canSendEmailApproval(
                $actor,
                (int) $batch->job_id
            );
    }

    public static function canManualAct(
        User $actor,
        AtsEmailApprovalBatch $batch,
        ?int $jobCreatorId
    ): bool {
        return (int) $actor->organization_id === (int) $batch->organization_id
            && (
                $actor->hasRole('super-admin')
                || (
                    $jobCreatorId !== null
                    && $jobCreatorId === (int) $actor->id
                )
                || (int) $batch->created_by === (int) $actor->id
            );
    }

    public function submitManualResponse(
        User $actor,
        int $batchId,
        int $itemId,
        int $batchRecipientId,
        string $status,
        string $remarks
    ): array {
        $remarks = trim($remarks);

        if (! in_array($status, ['approved', 'rejected'], true) || $remarks === '') {
            throw ValidationException::withMessages([
                'status' => 'A valid approval status and remarks are required.',
            ]);
        }

        return DB::transaction(function () use ($actor, $batchId, $itemId, $batchRecipientId, $status, $remarks) {
            // The public email responder locks the batch first as well. This
            // serializes email responses, manual responses and resend actions.
            $batch = AtsEmailApprovalBatch::query()
                ->where('organization_id', $actor->organization_id)
                ->lockForUpdate()
                ->findOrFail($batchId);

            $jobCreatorId = JobBasicDetail::query()
                ->whereKey($batch->job_id)
                ->value('recruiter_id');

            if (! self::canManualAct(
                $actor,
                $batch,
                $jobCreatorId === null ? null : (int) $jobCreatorId
            )) {
                throw new AuthorizationException(
                    'Only the super admin, job creator or email batch creator can respond on behalf of HR.'
                );
            }

            if (! in_array($batch->status, ['pending', 'in_progress'], true)) {
                throw ValidationException::withMessages([
                    'batch_id' => 'This email approval batch is already closed.',
                ]);
            }

            $recipient = AtsEmailApprovalBatchRecipient::query()
                ->where('batch_id', $batch->id)
                ->where('recipient_type', 'external_hr')
                ->whereKey($batchRecipientId)
                ->lockForUpdate()
                ->first();

            if (! $recipient) {
                throw ValidationException::withMessages([
                    'batch_recipient_id' => 'Select an HR recipient belonging to this batch.',
                ]);
            }

            $item = AtsEmailApprovalBatchItem::query()
                ->where('batch_id', $batch->id)
                ->whereKey($itemId)
                ->lockForUpdate()
                ->first();

            if (! $item || ! in_array($item->status, ['pending', 'in_progress'], true)) {
                throw ValidationException::withMessages([
                    'batch_item_id' => 'The candidate approval is not pending in this batch.',
                ]);
            }

            $mapping = CandidatePipelineMapping::query()
                ->whereKey($item->candidate_pipeline_mapping_id)
                ->where('pipeline_id', $batch->pipeline_id)
                ->where('job_id', $batch->job_id)
                ->whereHas('pipeline', fn ($q) => $q->where('organization_id', $batch->organization_id))
                ->lockForUpdate()
                ->firstOrFail();

            if ($mapping->status !== 'active' || $mapping->is_process_completed
                || (int) $mapping->pipeline_stage_id !== (int) $batch->pipeline_stage_id) {
                throw ValidationException::withMessages([
                    'batch_item_id' => 'Email approval stage is no longer active.',
                ]);
            }

            $approvalStage = PipelineStage::query()
                ->where('pipeline_id', $batch->pipeline_id)
                ->where('status', 'active')
                ->where('requires_email_approval', true)
                ->find($batch->pipeline_stage_id);

            if (! $approvalStage) {
                throw ValidationException::withMessages([
                    'pipeline_stage_id' => 'Invalid email approval stage.',
                ]);
            }

            $response = AtsEmailApprovalBatchResponse::query()
                ->where('batch_item_id', $item->id)
                ->where('batch_recipient_id', $recipient->id)
                ->lockForUpdate()
                ->first();

            if (! $response || $response->status !== 'pending') {
                throw ValidationException::withMessages([
                    'batch_recipient_id' => 'This HR has already responded or has no pending response for this candidate.',
                ]);
            }

            $previousStatus = $item->status;
            $reviewedAt = now();

            // Only this HR's pending vote is recorded. Never impersonate an
            // email response or overwrite another recipient's decision.
            $response->forceFill([
                'status' => $status,
                'remarks' => $remarks,
                'reviewed_by' => $actor->id,
                'reviewed_at' => $reviewedAt,
                'response_source' => 'manual',
            ])->save();

            $recipient->update(['last_responded_at' => $reviewedAt]);

            $counts = AtsEmailApprovalBatchResponse::query()
                ->where('batch_item_id', $item->id)
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')->pluck('total', 'status');

            $approved = (int) ($counts['approved'] ?? 0);
            $rejected = (int) ($counts['rejected'] ?? 0);
            $pending = (int) ($counts['pending'] ?? 0);
            $required = (int) $batch->required_approval_count;

            if ($required < 1 || $required > $approved + $rejected + $pending) {
                throw ValidationException::withMessages([
                    'required_approval_count' => 'Invalid required approval count.',
                ]);
            }

            // Same quorum rules as submitEmailResponse; no forced final result.
            $item->approved_count = $approved;
            $item->rejected_count = $rejected;
            $item->pending_count = $pending;

            if ($approved >= $required) {
                $item->status = 'completed';
            } elseif ($approved + $pending < $required) {
                $item->status = 'rejected';
            } else {
                $item->status = 'in_progress';
            }

            if (in_array($item->status, ['completed', 'rejected'], true)) {
                $item->completed_at = $reviewedAt;
                $item->completed_by = $actor->id;
                $item->remarks = $remarks;
            }

            $item->save();

            $stageBefore = (int) $mapping->pipeline_stage_id;

            if ($item->status === 'completed') {
                $mapping = CandidateRecruitmentStatusService::updateStatus(
                    $mapping, 'email_approved', $actor, $remarks,
                    'bulk_email_approval', (int) $item->id
                );
                $mapping = CandidateRecruitmentStatusService::moveToNextStage(
                    $mapping, (int) $batch->pipeline_stage_id, $actor,
                    $remarks, 'bulk_email_approval', (int) $item->id
                );
            } elseif ($item->status === 'rejected') {
                $mapping = $this->moveManualResponseToRejectionStage($mapping, $batch, $item, $actor, $remarks);
            }

            // Reuse the existing bulk email batch completion routine.
            $this->refreshBatchStatus($batch);

            AuditLogService::log(
                module: 'candidate_pipeline_mappings',
                entityType: 'candidate_pipeline_mapping',
                entityId: (int) $mapping->id,
                action: 'bulk_email_approval_manual_response',
                actor: $actor,
                data: [
                    'batch_id' => (int) $batch->id,
                    'batch_item_id' => (int) $item->id,
                    'batch_recipient_id' => (int) $recipient->id,
                    'recipient_type' => $recipient->recipient_type,
                    'recipient_id' => (int) $recipient->recipient_id,
                    'response_id' => (int) $response->id,
                    'previous_response_status' => 'pending',
                    'response_status' => $status,
                    'response_source' => 'manual',
                    'previous_item_status' => $previousStatus,
                    'item_status' => $item->status,
                    'required_approval_count' => $required,
                    'approved_count' => $approved,
                    'rejected_count' => $rejected,
                    'pending_count' => $pending,
                    'remarks' => $remarks,
                ],
                organizationId: (int) $batch->organization_id
            );

            return [
                'batch_id' => (int) $batch->id,
                'batch_status' => $batch->status,
                'batch_item_id' => (int) $item->id,
                'candidate_id' => $item->candidate_id,
                'candidate_pipeline_mapping_id' => (int) $mapping->id,
                'item_status' => $item->status,
                'required_approval_count' => $required,
                'approved_count' => $approved,
                'rejected_count' => $rejected,
                'pending_count' => $pending,
                'completed_by' => $item->completed_by,
                'completed_at' => $item->completed_at,
                'pipeline_stage_id' => (int) $mapping->pipeline_stage_id,
                'stage' => $mapping->stage,
                'stage_moved' => (int) $mapping->pipeline_stage_id !== $stageBefore,
                'recruitment_status' => $mapping->recruitment_status,
                'is_process_completed' => (bool) $mapping->is_process_completed,
                'response' => [
                    'id' => (int) $response->id,
                    'batch_recipient_id' => (int) $recipient->id,
                    'recipient_type' => $recipient->recipient_type,
                    'recipient_name' => $recipient->name,
                    'status' => $status,
                    'remarks' => $remarks,
                    'reviewed_by' => (int) $actor->id,
                    'reviewed_at' => $reviewedAt,
                    'response_source' => 'manual',
                ],
            ];
        }, 3);
    }

    private function moveManualResponseToRejectionStage(
        CandidatePipelineMapping $mapping,
        AtsEmailApprovalBatch $batch,
        AtsEmailApprovalBatchItem $item,
        User $actor,
        string $remarks
    ): CandidatePipelineMapping {
        $currentStage = $mapping->pipelineStage;
        $rejectionStage = PipelineStage::query()
            ->where('pipeline_id', $mapping->pipeline_id)
            ->where('status', 'active')
            ->where('is_rejection_stage', true)
            ->where('id', '!=', $mapping->pipeline_stage_id)
            ->orderBy('sort_order')->orderBy('id')->first();

        if (! $rejectionStage) {
            throw ValidationException::withMessages([
                'pipeline_stage_id' => 'Active rejection stage not found in this pipeline.',
            ]);
        }

        $mapping->update([
            'pipeline_stage_id' => $rejectionStage->id,
            'stage' => $rejectionStage->slug ?: $rejectionStage->name,
        ]);

        $mapping = CandidateRecruitmentStatusService::updateStatus(
            $mapping, 'rejected', $actor, $remarks, 'bulk_email_approval', (int) $item->id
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
            'response_source' => 'manual',
            'remarks' => $remarks,
        ];

        CandidateActivityLogger::log(
            $mapping, 'stage_moved', 'Moved to '.$rejectionStage->name,
            'Required bulk email approval count cannot be achieved.',
            [
                'actor_id' => $actor->id,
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
            actor: $actor,
            data: $data,
            organizationId: (int) $batch->organization_id
        );

        return $mapping->refresh();
    }
}
