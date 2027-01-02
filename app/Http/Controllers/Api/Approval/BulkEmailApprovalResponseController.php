<?php

namespace App\Http\Controllers\Api\Approval;

use App\Http\Controllers\Controller;
use App\Models\Approval\AtsEmailApprovalBatchItem;
use App\Models\Approval\AtsEmailApprovalBatchRecipient;
use App\Services\Approval\BulkEmailApprovalDeliveryService;
use App\Services\Approval\BulkEmailApprovalService;
use App\Services\Approval\WorkassistEmailResumeService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class BulkEmailApprovalResponseController extends Controller
{
    protected BulkEmailApprovalService $service;

    public function __construct(
        BulkEmailApprovalService $service
    ) {
        $this->service = $service;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Recipient Token
    |--------------------------------------------------------------------------
    */

    protected function resolveApprovalLink(
        string $token
    ): array {

        if (! preg_match('/^[A-Za-z0-9]{64}$/D', $token)) {
            abort(404, 'Invalid email approval link.');
        }

        try {

            $link = app(
                BulkEmailApprovalDeliveryService::class
            )->resolveToken($token);

        } catch (ModelNotFoundException $e) {

            abort(404, 'Invalid email approval link.');

        } catch (ValidationException $e) {

            $message = collect($e->errors())
                ->flatten()
                ->first();

            if ($message === 'Email approval link has expired.') {
                abort(410, 'Email approval link has expired.');
            }

            abort(404, 'Invalid email approval link.');
        }

        $batch = $link['batch'];

        $recipient = $link['recipient'];

        if (
            ! in_array(
                $batch->status,
                ['in_progress', 'completed'],
                true
            )
        ) {
            abort(403, 'This approval is no longer available.');
        }

        $recipient->setRelation('batch', $batch);

        // Use the expiry of the current email link.
        // This does not update the recipient in the database.
        $recipient->setAttribute(
            'token_expires_at',
            $link['token_expires_at']
        );

        return $link;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Candidate Access
    |--------------------------------------------------------------------------
    */

    protected function resolveItem(
        AtsEmailApprovalBatchRecipient $recipient,
        int $itemId,
        ?array $batchItemIds = null
    ): AtsEmailApprovalBatchItem {

        $item = AtsEmailApprovalBatchItem::query()
            ->where('batch_id', $recipient->batch_id)
            ->when(
                $batchItemIds !== null,
                function ($query) use ($batchItemIds) {
                    $query->whereIn('id', $batchItemIds);
                }
            )
            ->whereHas('responses', function ($query) use (
                $recipient
            ) {
                $query->where(
                    'batch_recipient_id',
                    $recipient->id
                );
            })
            ->find($itemId);

        if (! $item) {
            abort(404, 'Candidate approval not found.');
        }

        if (
            in_array(
                $item->status,
                ['skipped', 'expired'],
                true
            )
        ) {
            abort(403, 'Candidate approval is no longer available.');
        }

        return $item;
    }

    /*
    |--------------------------------------------------------------------------
    | Common Security Headers
    |--------------------------------------------------------------------------
    */

    protected function securityHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Show Public Approval Page
    |--------------------------------------------------------------------------
    */

    public function showResponsePage(string $token)
    {
        $link = $this->resolveApprovalLink($token);

        $recipient = $link['recipient'];

        $batch = $link['batch'];

        $batchItemIds = $link['batch_item_ids'];

        $items = AtsEmailApprovalBatchItem::query()
            ->where('batch_id', $batch->id)
            ->when(
                $batchItemIds !== null,
                function ($query) use ($batchItemIds) {
                    $query->whereIn('id', $batchItemIds);
                }
            )
            ->whereHas('responses', function ($query) use (
                $recipient
            ) {
                $query->where(
                    'batch_recipient_id',
                    $recipient->id
                );
            })
            ->with([
                'responses' => function ($query) use (
                    $recipient
                ) {
                    $query->where(
                        'batch_recipient_id',
                        $recipient->id
                    );
                },
            ])
            ->orderBy('id')
            ->get();
        $batch->setRelation('items', $items);

        $items->each(function ($item) {

            $response = $item->responses->first();

            $item->setAttribute(
                'recipient_response',
                $response?->status
            );

            $item->setAttribute(
                'recipient_remarks',
                $response?->remarks
            );

            $item->setAttribute(
                'recipient_reviewed_at',
                $response?->reviewed_at
            );

            $item->setAttribute(
                'can_respond',
                $response?->status === 'pending'
                && ! in_array(
                    $item->status,
                    ['skipped', 'expired'],
                    true
                )
            );
        });

        $summary = [
            'total_candidates' => $items->count(),

            'approved' => $items
                ->where('recipient_response', 'approved')
                ->count(),

            'rejected' => $items
                ->where('recipient_response', 'rejected')
                ->count(),

            'pending' => $items
                ->where('can_respond', true)
                ->count(),
        ];

        return response()->view(
            'email-approvals.bulk.respond',
            [
                'batch' => $batch,
                'recipient' => $recipient,
                'items' => $items,
                'summary' => $summary,
                'token' => $token,
            ],
            200,
            $this->securityHeaders()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Submit Candidate-Wise Approval
    |--------------------------------------------------------------------------
    */

    public function submitResponse(
        Request $request,
        string $token,
        int $itemId
    ) {
        $link = $this->resolveApprovalLink($token);

        $recipient = $link['recipient'];

        $this->resolveItem(
            $recipient,
            $itemId,
            $link['batch_item_ids']
        );

        $validated = $request->validate([
            'status' => 'required|in:approved,rejected',

            'remarks' => [
                'nullable',
                'required_if:status,rejected',
                'string',
                'max:5000',
            ],
        ]);

        try {

            $item = $this->service->submitEmailResponse(
                $token,
                $itemId,
                $validated['status'],
                $validated['remarks'] ?? null
            );

            return response()->view(
                'email-approvals.bulk.result',
                [
                    'success' => true,

                    'message' => 'Your response has been submitted successfully.',

                    'responseStatus' => $validated['status'],

                    'item' => $item,

                    'token' => $token,
                ],
                200,
                $this->securityHeaders()
            );

        } catch (ValidationException $e) {

            return response()->view(
                'email-approvals.bulk.result',
                [
                    'success' => false,

                    'message' => collect($e->errors())
                        ->flatten()
                        ->first(),

                    'responseStatus' => null,

                    'item' => null,

                    'token' => $token,
                ],
                422,
                $this->securityHeaders()
            );

        } catch (Throwable $e) {

            Log::error(
                'Bulk email approval response failed.',
                [
                    'batch_id' => $recipient->batch_id,
                    'recipient_id' => $recipient->id,
                    'batch_item_id' => $itemId,
                    'error_type' => get_class($e),
                ]
            );

            return response()->view(
                'email-approvals.bulk.result',
                [
                    'success' => false,

                    'message' => 'Unable to submit your response. Please try again.',

                    'responseStatus' => null,

                    'item' => null,

                    'token' => $token,
                ],
                500,
                $this->securityHeaders()
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Secure Candidate Resume View
    |--------------------------------------------------------------------------
    */

    public function viewResume(
        string $token,
        int $itemId
    ) {
        $link = $this->resolveApprovalLink($token);

        $recipient = $link['recipient'];

        $item = $this->resolveItem(
            $recipient,
            $itemId,
            $link['batch_item_ids']
        );

        if ($item->candidate_source === 'workassist_candidate') {
            try {
                return app(WorkassistEmailResumeService::class)->responseForItem(
                    $item,
                    (int) $recipient->batch->organization_id,
                    $this->securityHeaders()
                );
            } catch (ValidationException $e) {
                abort(404, 'Candidate resume not found.');
            }
        }

        if (
            ! $item->resume_url
            || $item->candidate_source !== 'ats_candidate'
            || ! $item->candidate_id
        ) {
            abort(404, 'Candidate resume not found.');
        }

        $path = ltrim(
            (string) parse_url(
                $item->resume_url,
                PHP_URL_PATH
            ),
            '/'
        );

        $path = rawurldecode($path);

        while (str_starts_with($path, 'storage/')) {
            $path = substr(
                $path,
                strlen('storage/')
            );
        }

        $prefix = 'candidate-resumes/'
            .$recipient->batch->organization_id.'/'
            .$item->candidate_id.'/';

        if (
            ! str_starts_with($path, $prefix)
            || str_contains($path, '..')
            || str_contains($path, '\\')
            || str_contains($path, "\0")
        ) {
            abort(403, 'Invalid resume path.');
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('public');

        if (! $disk->exists($path)) {
            abort(404, 'Candidate resume file not found.');
        }

        $extension = strtolower(
            pathinfo($path, PATHINFO_EXTENSION)
        );

        if (! in_array(
            $extension,
            ['pdf', 'doc', 'docx'],
            true
        )) {
            abort(403, 'Unsupported resume file type.');
        }

        $mimeType = match ($extension) {
            'pdf' => 'application/pdf',

            'doc' => 'application/msword',

            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        };

        $headers = array_merge(
            $this->securityHeaders(),
            [
                'Content-Type' => $mimeType,
            ]
        );

        $fileName = basename($path);

        if ($extension === 'pdf') {

            return $disk->response(
                $path,
                $fileName,
                $headers,
                'inline'
            );
        }

        return $disk->download(
            $path,
            $fileName,
            $headers
        );
    }
}
