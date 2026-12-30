<?php

namespace App\Jobs;

use App\Mail\BulkEmailApprovalMail;
use App\Models\Approval\AtsEmailApprovalBatch;
use App\Models\Approval\AtsEmailApprovalBatchRecipient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class SendBulkEmailApprovalJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $timeout = 120;

    public $backoff = [30, 60, 120];

    public bool $readOnlyCopy = false;

    public function __construct(
        public int $batchId,
        public int $recipientId,
        public bool $resend = false,
        bool $readOnlyCopy = false
    ) {
        $this->readOnlyCopy = $readOnlyCopy;

        $this->onQueue('default');
    }

    public function middleware(): array
    {
        $lockKey = $this->readOnlyCopy
            ? 'bulk-email-approval-copy-'.$this->batchId
            : 'bulk-email-approval-recipient-'.$this->recipientId;

        return [
            (new WithoutOverlapping($lockKey))
                ->releaseAfter(30)
                ->expireAfter(180),
        ];
    }

    public function handle(): void
    {
        if ($this->readOnlyCopy) {
            $this->sendReadOnlyCopy();

            return;
        }

        $token = Str::random(64);
        $tokenHash = hash('sha256', $token);

        $approvalUrl = route(
            'bulk-email-approvals.respond',
            ['token' => $token]
        );

        $prepared = DB::transaction(function () use ($tokenHash) {

            $batch = AtsEmailApprovalBatch::query()
                ->lockForUpdate()
                ->find($this->batchId);

            if (
                ! $batch ||
                ! in_array($batch->status, ['pending', 'in_progress'], true)
            ) {
                return null;
            }

            $recipient = AtsEmailApprovalBatchRecipient::query()
                ->where('batch_id', $batch->id)
                ->lockForUpdate()
                ->find($this->recipientId);

            if (
                ! $recipient ||
                (! $this->resend && $recipient->email_status === 'sent')
            ) {
                return null;
            }
            if (
                $this->resend
                && (
                    $recipient->recipient_type !== 'external_hr'
                    || (int) $recipient->send_count < 1
                )
            ) {
                return null;
            }

            $hasPending = $recipient->responses()
                ->where('status', 'pending')
                ->whereHas('item', function ($query) use ($batch) {
                    $query->where('batch_id', $batch->id)
                        ->whereIn('status', ['pending', 'in_progress']);
                })
                ->exists();

            if (! $hasPending) {
                return null;
            }

            $recipient->update([
                'approval_token_hash' => $tokenHash,
                'token_expires_at' => now()->addDays(
                    (int) $batch->validity_days
                ),
                'email_status' => 'pending',
                'failure_reason' => null,
            ]);

            if ($batch->status === 'pending') {
                $batch->update([
                    'status' => 'in_progress',
                ]);
            }

            $batch->items()
                ->where('status', 'pending')
                ->update([
                    'status' => 'in_progress',
                ]);

            return [$batch, $recipient];

        }, 3);

        if (! $prepared) {
            return;
        }

        [$batch, $recipient] = $prepared;

        // Local testing: never send to actual recipients.
       $recipientEmail = (
    app()->environment('local')
    || config('bulk_email_approval.test_email_only', false)
)
    ? 'shashank.mor@workassist.in'
    : $recipient->email;

        try {

            Mail::to($recipientEmail)->send(
                new BulkEmailApprovalMail(
                    $batch->fresh(['items']),
                    $recipient->fresh(),
                    $approvalUrl
                )
            );

        } catch (Throwable $e) {

            AtsEmailApprovalBatchRecipient::query()
                ->where('id', $recipient->id)
                ->where('batch_id', $batch->id)
                ->where('approval_token_hash', $tokenHash)
                ->update([
                    'email_status' => 'failed',
                    'failure_reason' => Str::limit(
                        $e->getMessage(),
                        1000
                    ),
                    'approval_token_hash' => null,
                    'token_expires_at' => null,
                ]);

            Log::error('Bulk email approval delivery failed.', [
                'batch_id' => $this->batchId,
                'recipient_id' => $this->recipientId,
                'error_type' => get_class($e),
            ]);

            throw $e;
        }

        DB::transaction(function () use ($tokenHash) {

            $batch = AtsEmailApprovalBatch::query()
                ->lockForUpdate()
                ->find($this->batchId);

            if (! $batch) {
                return;
            }

            $recipient = AtsEmailApprovalBatchRecipient::query()
                ->where('batch_id', $batch->id)
                ->lockForUpdate()
                ->find($this->recipientId);

            if (
                ! $recipient ||
                $recipient->approval_token_hash !== $tokenHash
            ) {
                return;
            }

            $recipient->update([
                'email_status' => 'sent',
                'email_sent_at' => $recipient->email_sent_at ?? now(),
                'last_sent_at' => now(),
                'send_count' => (int) $recipient->send_count + 1,
                'failure_reason' => null,
            ]);

            if (! $batch->sent_at) {
                $batch->update([
                    'sent_at' => now(),
                ]);
            }

        }, 3);
    }

    private function sendReadOnlyCopy(): void
    {
        $batch = AtsEmailApprovalBatch::with([
            'items',
            'recipients',
        ])->find($this->batchId);

        if (
            ! $batch
            || in_array($batch->status, ['skipped', 'expired'], true)
        ) {
            return;
        }

        $toEmails = $batch->recipients
            ->where('recipient_type', 'external_hr')
            ->pluck('email')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $internalRecipients = AtsEmailApprovalBatchRecipient::query()
            ->where('batch_id', $batch->id)
            ->where('recipient_type', 'internal_owner')
            ->whereDoesntHave('responses')
            ->where('email_status', '!=', 'sent')
            ->get();

        $ccEmails = $internalRecipients
            ->pluck('email')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($toEmails) || empty($ccEmails)) {
            return;
        }

        $internalRecipientIds = $internalRecipients
            ->pluck('id')
            ->all();

        if (
    app()->environment('local')
    || config('bulk_email_approval.test_email_only', false)
) {
    $toEmails = ['shashank.mor@workassist.in'];
    $ccEmails = [];
}

        try {

            Mail::to($toEmails)
                ->cc($ccEmails)
                ->send(
                    new BulkEmailApprovalMail(
                        $batch,
                        null,
                        null,
                        true
                    )
                );

        } catch (Throwable $e) {

            AtsEmailApprovalBatchRecipient::query()
                ->where('batch_id', $batch->id)
                ->whereIn('id', $internalRecipientIds)
                ->update([
                    'email_status' => 'failed',
                    'failure_reason' => Str::limit(
                        $e->getMessage(),
                        1000
                    ),
                ]);

            throw $e;
        }

        DB::transaction(function () use ($internalRecipients) {

            foreach ($internalRecipients as $recipient) {

                $recipient->update([
                    'email_status' => 'sent',
                    'email_sent_at' => $recipient->email_sent_at ?? now(),
                    'last_sent_at' => now(),
                    'send_count' => (int) $recipient->send_count + 1,
                    'failure_reason' => null,
                ]);
            }

        }, 3);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Bulk email approval queue job failed.', [
            'batch_id' => $this->batchId,
            'recipient_id' => $this->recipientId,
            'error_type' => get_class($exception),
        ]);
    }
}
