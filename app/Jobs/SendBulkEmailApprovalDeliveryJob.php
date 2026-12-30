<?php

namespace App\Jobs;

use App\Mail\BulkEmailApprovalMail;
use App\Models\Approval\AtsEmailApprovalBatch;
use App\Models\Approval\AtsEmailApprovalBatchDelivery;
use App\Models\Approval\AtsEmailApprovalBatchRecipient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SendBulkEmailApprovalDeliveryJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable,
        InteractsWithQueue,
        Queueable,
        SerializesModels;

    public $tries = 3;

    public $timeout = 120;

    public $backoff = [30, 60, 120];

    public function __construct(
        public int $deliveryId,
        public ?string $token
    ) {
        $this->onQueue('default');
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                'bulk-email-delivery-'.$this->deliveryId
            ))
                ->releaseAfter(30)
                ->expireAfter(180),
        ];
    }

    public function handle(): void
    {
        $reference =
            AtsEmailApprovalBatchDelivery::query()
                ->find($this->deliveryId);

        if (! $reference) {
            return;
        }

        $prepared = DB::transaction(function () use ($reference) {

            $batch = AtsEmailApprovalBatch::query()
                ->lockForUpdate()
                ->find($reference->batch_id);

            if (
                ! $batch
                || in_array(
                    $batch->status,
                    ['skipped', 'expired'],
                    true
                )
            ) {
                return null;
            }

            $delivery =
                AtsEmailApprovalBatchDelivery::query()
                    ->where('batch_id', $batch->id)
                    ->lockForUpdate()
                    ->find($this->deliveryId);

            if (
                ! $delivery
                || $delivery->email_status === 'sent'
            ) {
                return null;
            }

            $ids = array_values(
                array_unique(
                    array_map(
                        'intval',
                        $delivery->batch_item_ids ?? []
                    )
                )
            );

            if (
                ! $ids
                || $batch->items()
                    ->whereIn('id', $ids)
                    ->count() !== count($ids)
            ) {
                throw new RuntimeException(
                    'Invalid approval delivery items.'
                );
            }

            $readOnly =
                $delivery->delivery_type === 'read_only_copy';

            $recipient = null;

            if ($readOnly) {

                if (
                    $delivery->batch_recipient_id !== null
                    || $this->token !== null
                ) {
                    throw new RuntimeException(
                        'Invalid read-only email delivery.'
                    );
                }

                $to = $batch->recipients()
                    ->where('recipient_type', 'external_hr')
                    ->pluck('email')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                $contacts = $batch->recipients()
                    ->where('recipient_type', 'internal_owner')
                    ->whereDoesntHave('responses')
                    ->get();

                $cc = $contacts->pluck('email')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                if (! $to || ! $cc) {
                    throw new RuntimeException(
                        'Read-only email recipients are missing.'
                    );
                }

            } else {

                if (
                    $delivery->delivery_type !== 'external_approval'
                    || ! $this->token
                    || ! hash_equals(
                        (string) $delivery->approval_token_hash,
                        hash('sha256', $this->token)
                    )
                ) {
                    throw new RuntimeException(
                        'Invalid approval delivery token.'
                    );
                }

                $recipient = $batch->recipients()
                    ->where('recipient_type', 'external_hr')
                    ->lockForUpdate()
                    ->findOrFail($delivery->batch_recipient_id);

                $contacts = collect([$recipient]);

                $to = [$recipient->email];

                $cc = [];

                if (! $delivery->token_expires_at) {

                    $delivery->token_expires_at =
                        now()->addDays(
                            (int) $batch->validity_days
                        );

                } elseif (
                    now()->greaterThanOrEqualTo(
                        $delivery->token_expires_at
                    )
                ) {
                    throw new RuntimeException(
                        'Approval delivery has expired.'
                    );
                }

                if ($batch->status === 'pending') {

                    $batch->update([
                        'status' => 'in_progress',
                    ]);
                }

                $batch->items()
                    ->whereIn('id', $ids)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'in_progress',
                    ]);
            }

            $delivery->email_status = 'pending';

            $delivery->failure_reason = null;

            $delivery->save();

            return [
                $batch,
                $delivery,
                $recipient,
                $readOnly,
                $ids,
                $to,
                $cc,
                $contacts->pluck('id')->all(),
            ];

        }, 3);

        if (! $prepared) {
            return;
        }

        [
            $batch,
            $delivery,
            $recipient,
            $readOnly,
            $ids,
            $to,
            $cc,
            $contactIds,
        ] = $prepared;

        // Preserve existing local testing email.

       if (
    app()->environment('local')
    || config('bulk_email_approval.test_email_only', false)
) {
    $to = ['shashank.mor@workassist.in'];
    $cc = [];
}

        try {

            $url = $readOnly
                ? null
                : route(
                    'bulk-email-approvals.respond',
                    ['token' => $this->token]
                );

            Mail::to($to)
                ->cc($cc)
                ->send(
                    new BulkEmailApprovalMail(
                        $batch->fresh(['items']),
                        $recipient,
                        $url,
                        $readOnly,
                        $ids
                    )
                );

        } catch (Throwable $e) {

            $reason = Str::limit(
                $e->getMessage(),
                1000
            );

            AtsEmailApprovalBatchDelivery::query()
                ->whereKey($delivery->id)
                ->where('email_status', '!=', 'sent')
                ->update([
                    'email_status' => 'failed',
                    'failure_reason' => $reason,
                ]);

            AtsEmailApprovalBatchRecipient::query()
                ->where('batch_id', $batch->id)
                ->whereIn('id', $contactIds)
                ->where('send_count', 0)
                ->update([
                    'email_status' => 'failed',
                    'failure_reason' => $reason,
                ]);

            throw $e;
        }

        DB::transaction(function () use (
            $batch,
            $delivery,
            $contactIds,
            $readOnly
        ) {

            $lockedBatch =
                AtsEmailApprovalBatch::query()
                    ->lockForUpdate()
                    ->find($batch->id);

            if (! $lockedBatch) {
                return;
            }

            $locked =
                AtsEmailApprovalBatchDelivery::query()
                    ->where('batch_id', $batch->id)
                    ->lockForUpdate()
                    ->find($delivery->id);

            if (
                ! $locked
                || $locked->email_status === 'sent'
            ) {
                return;
            }

            $locked->update([
                'email_status' => 'sent',
                'email_sent_at' => now(),
                'failure_reason' => null,
            ]);

            $recipients =
                AtsEmailApprovalBatchRecipient::query()
                    ->where('batch_id', $batch->id)
                    ->whereIn('id', $contactIds)
                    ->lockForUpdate()
                    ->get();

            foreach ($recipients as $recipient) {

                $recipient->update([
                    'email_status' => 'sent',

                    'email_sent_at' => $recipient->email_sent_at ?? now(),

                    'last_sent_at' => now(),

                    'send_count' => (int) $recipient->send_count + 1,

                    'failure_reason' => null,
                ]);
            }

            if (! $readOnly && ! $lockedBatch->sent_at) {

                $lockedBatch->update([
                    'sent_at' => now(),
                ]);
            }

        }, 3);
    }
}
