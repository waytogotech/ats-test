<?php

namespace App\Services\Approval;

use App\Jobs\SendBulkEmailApprovalDeliveryJob;
use App\Models\Approval\AtsEmailApprovalBatch;
use App\Models\Approval\AtsEmailApprovalBatchDelivery;
use App\Models\Approval\AtsEmailApprovalBatchRecipient;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BulkEmailApprovalDeliveryService
{
    public function isPartialBatch(int $batchId): bool
    {
        return AtsEmailApprovalBatchDelivery::query()
            ->where('batch_id', $batchId)
            ->exists();
    }

    public function queue(
        AtsEmailApprovalBatch $batch,
        ?AtsEmailApprovalBatchRecipient $recipient,
        array $itemIds,
        int $actorId
    ): void {

        $itemIds = array_values(
            array_unique(array_map('intval', $itemIds))
        );

        if (
            ! $itemIds
            || $batch->items()
                ->whereIn('id', $itemIds)
                ->count() !== count($itemIds)
            || (
                $recipient
                && (
                    (int) $recipient->batch_id !== (int) $batch->id
                    || $recipient->recipient_type !== 'external_hr'
                )
            )
        ) {
            throw ValidationException::withMessages([
                'delivery' => 'Invalid email delivery candidates or recipient.',
            ]);
        }

        $token = $recipient ? Str::random(64) : null;

        $delivery = AtsEmailApprovalBatchDelivery::create([
            'batch_id' => $batch->id,
            'batch_recipient_id' => $recipient?->id,

            'delivery_type' => $recipient
                ? 'external_approval'
                : 'read_only_copy',

            'batch_item_ids' => $itemIds,

            'approval_token_hash' => $token
                ? hash('sha256', $token)
                : null,

            'email_status' => 'pending',
            'created_by' => $actorId,
        ]);

        SendBulkEmailApprovalDeliveryJob::dispatch(
            (int) $delivery->id,
            $token
        )->afterCommit();
    }

    public function resolveToken(
        string $token,
        bool $lock = false
    ): array {

        $hash = hash('sha256', $token);

        $reference = AtsEmailApprovalBatchDelivery::query()
            ->where('approval_token_hash', $hash)
            ->where('delivery_type', 'external_approval')
            ->first();

        if ($reference) {

            $batch = AtsEmailApprovalBatch::query()
                ->when(
                    $lock,
                    fn ($q) => $q->lockForUpdate()
                )
                ->findOrFail($reference->batch_id);

            $delivery = AtsEmailApprovalBatchDelivery::query()
                ->where('batch_id', $batch->id)
                ->where('delivery_type', 'external_approval')
                ->where('approval_token_hash', $hash)
                ->when(
                    $lock,
                    fn ($q) => $q->lockForUpdate()
                )
                ->findOrFail($reference->id);

            $recipient = AtsEmailApprovalBatchRecipient::query()
                ->where('batch_id', $batch->id)
                ->where('recipient_type', 'external_hr')
                ->when(
                    $lock,
                    fn ($q) => $q->lockForUpdate()
                )
                ->findOrFail($delivery->batch_recipient_id);

            $expiry = $delivery->token_expires_at;

            $itemIds = array_values(
                array_unique(
                    array_map(
                        'intval',
                        $delivery->batch_item_ids ?? []
                    )
                )
            );

            if (! $itemIds) {
                throw ValidationException::withMessages([
                    'token' => 'Invalid email approval link.',
                ]);
            }

        } else {

            // Preserve existing legacy external HR approval links.

            $recipientReference =
                AtsEmailApprovalBatchRecipient::query()
                    ->where('approval_token_hash', $hash)
                    ->where('recipient_type', 'external_hr')
                    ->firstOrFail();

            $batch = AtsEmailApprovalBatch::query()
                ->when(
                    $lock,
                    fn ($q) => $q->lockForUpdate()
                )
                ->findOrFail($recipientReference->batch_id);

            $recipient = AtsEmailApprovalBatchRecipient::query()
                ->where('batch_id', $batch->id)
                ->where('approval_token_hash', $hash)
                ->where('recipient_type', 'external_hr')
                ->when(
                    $lock,
                    fn ($q) => $q->lockForUpdate()
                )
                ->firstOrFail();

            $expiry = $recipient->token_expires_at;

            $itemIds = null;
        }

        if (
            ! $expiry
            || now()->greaterThanOrEqualTo($expiry)
        ) {
            throw ValidationException::withMessages([
                'token' => 'Email approval link has expired.',
            ]);
        }

        return [
            'batch' => $batch,
            'recipient' => $recipient,
            'batch_item_ids' => $itemIds,
            'token_expires_at' => $expiry,
        ];
    }
}
