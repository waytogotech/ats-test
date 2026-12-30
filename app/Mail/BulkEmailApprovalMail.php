<?php

namespace App\Mail;

use App\Models\Approval\AtsEmailApprovalBatch;
use App\Models\Approval\AtsEmailApprovalBatchRecipient;
use App\Services\Approval\BulkEmailApprovalTrackerService;
use App\Services\Approval\WorkassistEmailResumeService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class BulkEmailApprovalMail extends Mailable
{
    use Queueable, SerializesModels;

    public ?array $batchItemIds = null;

    public function __construct(
        public AtsEmailApprovalBatch $batch,
        public ?AtsEmailApprovalBatchRecipient $recipient,
        public ?string $approvalUrl,
        public bool $readOnly = false,
        ?array $batchItemIds = null
    ) {
        $this->batchItemIds = $batchItemIds;
    }

    public function build()
    {
        $tracker = app(BulkEmailApprovalTrackerService::class);

        $selectedFields = $tracker->normalizeSelectedFields(
            $this->batch->selected_fields
        );

        $fieldMaster = collect(
            $tracker->fieldMaster()
        )->keyBy('key');

        $columns = collect($selectedFields)
            ->map(fn ($key) => $fieldMaster->get($key))
            ->filter()
            ->values()
            ->all();

        $items = $this->batch->items;

        if ($this->batchItemIds !== null) {

            $selectedItemIds = collect($this->batchItemIds)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            $items = $items
                ->whereIn('id', $selectedItemIds->all())
                ->values();

            if (
                $selectedItemIds->isEmpty()
                || $items->count() !== $selectedItemIds->count()
            ) {
                throw new RuntimeException(
                    'Invalid selected batch items for email delivery.'
                );
            }
        }

        $jobDetails = $this->batch->job_snapshot ?? [];

        $resumeLinks = [];

        $token = null;

        if (! $this->readOnly) {

            if (! $this->recipient || ! $this->approvalUrl) {
                throw new RuntimeException(
                    'Invalid approval recipient or URL.'
                );
            }

            $token = basename(
                (string) parse_url(
                    $this->approvalUrl,
                    PHP_URL_PATH
                )
            );

            if (! preg_match('/^[a-zA-Z0-9]{64}$/D', $token)) {
                throw new RuntimeException(
                    'Invalid approval link token.'
                );
            }
        }

        $mail = $this
            ->subject($this->batch->email_subject)
            ->view('email-approvals.bulk.email');

        foreach ($items as $item) {

            if ($item->candidate_source === 'workassist_candidate') {
                $resumes = app(WorkassistEmailResumeService::class);
                $path = $resumes->pathForItem(
                    $item,
                    (int) $this->batch->organization_id
                );

                if (! $this->readOnly) {
                    $resumeLinks[$item->id] = route(
                        'bulk-email-approvals.resume',
                        ['token' => $token, 'itemId' => $item->id]
                    );
                }

                $mail->attachFromStorageDisk(
                    'local',
                    $path,
                    $resumes->fileNameForItem($item, $path)
                );

                continue;
            }

            $urlPath = (string) parse_url(
                (string) $item->resume_url,
                PHP_URL_PATH
            );

            $prefix = '/storage/candidate-resumes/'
                .(int) $this->batch->organization_id.'/'
                .(int) $item->candidate_id.'/';

            if (! str_starts_with($urlPath, $prefix)) {
                throw new RuntimeException(
                    'Invalid resume path for item '.$item->id
                );
            }

            $filename = rawurldecode(
                substr($urlPath, strlen($prefix))
            );

            $extension = strtolower(
                pathinfo($filename, PATHINFO_EXTENSION)
            );

            if (
                $filename === ''
                || str_contains($filename, '/')
                || str_contains($filename, '\\')
                || str_contains($filename, '..')
                || str_contains($filename, "\0")
                || ! in_array(
                    $extension,
                    ['pdf', 'doc', 'docx'],
                    true
                )
            ) {
                throw new RuntimeException(
                    'Invalid resume filename for item '.$item->id
                );
            }

            $path = substr(
                $prefix,
                strlen('/storage/')
            ).$filename;

            if (! Storage::disk('public')->exists($path)) {
                throw new RuntimeException(
                    'Resume file missing for item '.$item->id
                );
            }

            if (! $this->readOnly) {

                $resumeLinks[$item->id] = route(
                    'bulk-email-approvals.resume',
                    [
                        'token' => $token,
                        'itemId' => $item->id,
                    ]
                );
            }

            $mail->attachFromStorageDisk(
                'public',
                $path,
                'Candidate_'.$item->candidate_id
                    .'_CV.'.$extension
            );
        }

        return $mail->with([
            'batch' => $this->batch,
            'recipient' => $this->recipient,
            'items' => $items,
            'approvalUrl' => $this->approvalUrl,
            'columns' => $columns,
            'jobDetails' => $jobDetails,
            'resumeLinks' => $resumeLinks,
            'readOnly' => $this->readOnly,
        ]);
    }
}
