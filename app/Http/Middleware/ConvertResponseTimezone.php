<?php

namespace App\Http\Middleware;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ConvertResponseTimezone
{
    protected string $timezone = 'Asia/Kolkata';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $response instanceof JsonResponse || ! $response->isSuccessful()) {
            return $response;
        }

        $data = json_decode($response->getContent());

        if (! is_object($data)) {
            return $response;
        }

        $before = json_encode($data);
        if ($request->is('api/candidates/*/preview') &&
            isset($data->data) && is_object($data->data) &&
            ($data->data->candidate_source ?? null) === 'ats_candidate') {
            $this->convertDates($data);
            $this->normalizeAdditionalDates($data->data);
            foreach ($data->data->notes ?? [] as $note) {
                if (is_object($note)) {
                    $this->convertFields($note, ['created_at', 'created_on'], $this->timezone);
                    $this->refreshAgo($note, 'created_at', 'created_at_ago');
                }
            }
        } else {
            $action = $request->route()?->getActionName() ?? '';
            $this->convertModule($data, $action);
        }

        // ATS job preview: preserve job wall-clock dates; normalize audit and language.
        if (isset($data->data) && is_object($data->data) &&
            ($data->data->job_source ?? null) === 'ats_jobs_only' &&
            isset($data->data->ats_job_id, $data->data->approval_details)) {
            $this->normalizeAtsJobPreviewDates($data->data);
        }

        // ATS job approval list: normalize only verified audit timestamps.
        if (isset($data->data) && is_object($data->data)) {
            $this->normalizeJobApprovalListDates($data->data);
            $this->normalizeCvApprovalListDates($data->data);
            $this->normalizeDirectApprovalDates($data->data, $request->route()?->getActionName() ?? '');
        }

        // Global fallback: only unambiguous non-UTC offsets. Legacy Z values
        // may actually be IST, so unknown UTC-labelled values are not guessed.
        $this->convertExplicitOffsets($data);

        if (json_encode($data) !== $before) {
            $response->setData($data);
        }

        return $response;
    }

    // Only source-verified fields. Unknown or external payloads stay untouched.
    protected function convertModule($node, string $action): void
    {
        if (! is_object($node) && ! is_array($node)) {
            return;
        }
        if (is_object($node)) {
            $controller = explode('@', $action)[0];
            $controller = substr($controller, strrpos($controller, '\\') + 1);
            switch ($controller) {
                case 'ResumeBulkImportController':
                    $this->convertFields($node, ['started_at', 'completed_at', 'upload_completed_at', 'save_completed_at', 'parsed_at'], 'UTC');
                    break;
                case 'CandidateController':
                    if (str_ends_with($action, '@candidateFileProcessStatus')) {
                        $this->convertFields($node, ['started_at', 'completed_at'], 'UTC');
                    }
                    if (($node->candidate_source ?? null) === 'ats_candidate' &&
                        property_exists($node, 'is_ats_registered')) {
                        $this->convertFields($node, ['created_at', 'updated_at'], 'UTC');
                    }
                    break;
                case 'AtsNotificationController':
                    if (property_exists($node, 'is_read')) {
                        $this->convertFields($node, ['created_at', 'read_at'], 'UTC');
                    }
                    break;
                case 'CandidateActivityController':
                    if (property_exists($node, 'occurred_at')) {
                        $this->convertFields($node, ['occurred_at', 'occurred_at_display'], $this->timezone);
                        $this->convertFields($node, ['created_at', 'updated_at'], 'UTC');
                        $this->refreshAgo($node, 'occurred_at', 'occurred_at_ago');
                    }
                    break;
                case 'CvApprovalController':
                    if (property_exists($node, 'requested_at')) {
                        $this->convertFields($node, ['requested_at'], $this->timezone);
                        $this->convertFields($node, ['reviewed_at'], 'UTC');
                    }
                    break;
                case 'PipelineController':
                    if (isset($node->mapping_id, $node->mapping) && is_object($node->mapping)) {
                        $this->convertFields($node->mapping, ['created_at', 'updated_at'], 'UTC');
                        $this->convertFields($node, ['reviewed_at', 'created_at'], 'UTC');
                        $this->convertFields($node, ['requested_at'], $this->timezone);
                    }
                    $this->convertFields($node, ['pipeline_tagged_at'], 'UTC');
                    break;
                case 'EmailApprovalController':

                    // Email Approval Master Record
                    if (
                        property_exists($node, 'candidate_pipeline_mapping_id') &&
                        property_exists($node, 'required_approval_count')
                    ) {
                        $this->convertFields(
                            $node,
                            [
                                'created_at',
                                'updated_at',
                                'completed_at',
                            ],
                            'UTC'
                        );
                    }

                    // Email Approval Recipient Record
                    if (
                        property_exists($node, 'recipient_type') &&
                        property_exists($node, 'recipient_id')
                    ) {
                        $this->convertFields(
                            $node,
                            [
                                'created_at',
                                'updated_at',
                                'email_sent_at',
                                'last_sent_at',
                                'reviewed_at',
                                'token_expires_at',
                                'token_used_at',
                            ],
                            'UTC'
                        );
                    }

                    break;
                case 'InterviewController':
                    if (property_exists($node, 'interview_date') && property_exists($node, 'start_time')) {
                        $this->convertFields($node, ['created_at', 'updated_at', 'decision_at'], 'UTC');
                    }
                    if (property_exists($node, 'connected_at') && property_exists($node, 'last_updated_at')) {
                        $this->convertFields($node, ['connected_at', 'last_updated_at'], 'UTC');
                    }
                    break;
                case 'DashboardController':
                    if (isset($node->task_id, $node->calling_status) && property_exists($node, 'date_time')) {
                        $this->convertFields($node, ['date_time'], 'UTC');
                        $this->convertFields($node, ['reminder_at'], $this->timezone);
                    }
                    break;
                case 'ApprovalQueryController':
                    if (
                        property_exists($node, 'query_number') &&
                        property_exists($node, 'approval_type')
                    ) {
                        $this->convertFields(
                            $node,
                            [
                                'created_at',
                                'updated_at',
                                'last_replied_at',
                                'closed_at',
                            ],
                            'UTC'
                        );

                        foreach ($node->conversation ?? [] as $event) {
                            if (
                                is_object($event) &&
                                property_exists($event, 'event_id')
                            ) {
                                $this->convertFields(
                                    $event,
                                    ['datetime'],
                                    'UTC'
                                );
                            }
                        }
                    }
                    break;
                case 'WorkManageController':
                    if (property_exists($node, 'work_manage_task_id') && property_exists($node, 'calling_status')) {
                        $this->convertFields($node, ['created_at', 'updated_at', 'date_time'], 'UTC');
                        $this->convertFields($node, ['reminder_at'], $this->timezone);
                    }
                    if (property_exists($node, 'requested_at') && property_exists($node, 'reviewed_at')) {
                        $this->convertFields($node, ['requested_at'], $this->timezone);
                        $this->convertFields($node, ['reviewed_at'], 'UTC');
                    }
                    break;
            }
        }
        foreach ($node as $key => $child) {
            // Arbitrary metadata and historical snapshots have no universal timezone.
            if (in_array((string) $key, ['metadata', 'redirect_data', 'audit_history', 'activity_logs', 'changed_fields'], true)) {
                continue;
            }
            if (is_object($child) || is_array($child)) {
                $this->convertModule($child, $action);
            }
        }
    }

    protected function convertExplicitOffsets($node): void
    {
        if (! is_object($node) && ! is_array($node)) {
            return;
        }
        foreach ($node as $key => $value) {
            if (in_array((string) $key, ['metadata', 'redirect_data', 'audit_history', 'activity_logs', 'changed_fields'], true)) {
                continue;
            }
            if (is_object($value) || is_array($value)) {
                $this->convertExplicitOffsets($value);

                continue;
            }
            if (! is_object($node) || ! is_string($value) ||
                ! preg_match('/(?:_at|_on|_date|_time|_datetime)$|^datetime$/', (string) $key) ||
                ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?[+-]\d{2}:\d{2}$/', $value)) {
                continue;
            }
            // Do not change interview scheduling values without their paired timezone.
            if (in_array((string) $key, ['start_time', 'end_time', 'scheduled_at', 'interview_date'], true)) {
                continue;
            }
            try {
                $date = Carbon::parse($value);
                if ($date->getOffset() !== 0 && $date->getOffset() !== 19800) {
                    $node->{$key} = $date->setTimezone($this->timezone)->format('Y-m-d\TH:i:sP');
                }
            } catch (\Throwable $e) {
                // Preserve original value.
            }
        }
    }

    protected function convertFields(object $node, array $fields, string $source): void
    {
        foreach ($fields as $field) {
            if (isset($node->{$field}) && is_string($node->{$field})) {
                $node->{$field} = $this->convertDate($node->{$field}, $source);
            }
        }
    }

    protected function refreshAgo(object $node, string $field, string $ago): void
    {
        if (! empty($node->{$field}) && property_exists($node, $ago)) {
            try {
                $node->{$ago} = Carbon::parse($node->{$field}, $this->timezone)->diffForHumans();
            } catch (\Throwable $e) {
                // Preserve original value.
            }
        }
    }

    protected function convertDates($data, string $path = ''): void
    {
        if (! is_object($data) && ! is_array($data)) {
            return;
        }

        foreach ($data as $key => $value) {
            $currentPath = $path === '' ? (string) $key : $path.'.'.$key;

            if (is_object($value) || is_array($value)) {
                $this->convertDates($value, $currentPath);

                continue;
            }

            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $source = $this->sourceTimezone($currentPath);

            if ($source !== null && is_object($data)) {
                $data->{$key} = $this->convertDate($value, $source);
            }
        }
    }

    protected function sourceTimezone(string $path): ?string
    {
        $path = preg_replace('/\.\d+(?=\.|$)/', '.*', $path);

        $utcFields = [
            'data.created_at',
            'data.updated_at',
            'data.candidate_information.created_on',
            'data.candidate_information.last_updated_on',
            'data.documents.items.*.uploaded_on',
            'data.work_management.tasks.*.created_at',
            'data.work_management.tasks.*.updated_at',
            'data.work_management.tasks.*.cv_approval.reviewed_at',
            'data.work_management.tasks.*.audit_history.*.data.task_candidate.created_at',
            'data.work_management.tasks.*.audit_history.*.data.task_candidate.updated_at',
        ];

        $istFields = [
            'data.activity_feed.*.occurred_at',
            'data.activity_feed.*.created_on',
            'data.work_management.tasks.*.cv_approval.requested_at',
            'data.work_management.tasks.*.reminder_at',
        ];

        if (in_array($path, $utcFields, true)) {
            return 'UTC';
        }

        if (in_array($path, $istFields, true)) {
            return $this->timezone;
        }

        return null;
    }

    protected function convertDate(string $value, string $source): string
    {
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value)) {
                $date = Carbon::parse($value);

                // Legacy IST wall-clock values incorrectly labelled UTC.
                if ($source === $this->timezone && $date->getOffset() === 0) {
                    $date = Carbon::parse($date->format('Y-m-d H:i:s.u'), $this->timezone);
                }

                return $date->setTimezone($this->timezone)->format('Y-m-d\TH:i:sP');
            }

            if (preg_match('/^\d{2} [A-Za-z]{3} \d{4}, \d{2}:\d{2} (AM|PM)$/', $value)) {
                return Carbon::createFromFormat('!d M Y, h:i A', $value, $source)
                    ->setTimezone($this->timezone)->format('d M Y, h:i A');
            }

            if (preg_match('/^[A-Za-z]{3} \d{2}, \d{4} \d{2}:\d{2} (AM|PM)$/', $value)) {
                return Carbon::createFromFormat('!M d, Y h:i A', $value, $source)
                    ->setTimezone($this->timezone)->format('M d, Y h:i A');
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) {
                return Carbon::createFromFormat('!Y-m-d H:i:s', $value, $source)
                    ->setTimezone($this->timezone)->format('Y-m-d H:i:s');
            }
        } catch (\Throwable $e) {
            return $value;
        }

        return $value;
    }

    protected function normalizeAtsJobPreviewDates(object $data): void
    {
        if (isset($data->language) && is_object($data->language)) {
            $this->convertFields($data->language, ['created_at', 'updated_at'], 'UTC');
        }

        foreach ($data->audit_log->activity_logs ?? [] as $event) {
            if (! is_object($event) || empty($event->datetime) ||
                ! is_string($event->datetime) ||
                ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $event->datetime)) {
                continue;
            }

            try {
                $date = Carbon::createFromFormat('!Y-m-d H:i:s', $event->datetime, 'UTC')
                    ->setTimezone($this->timezone);
                if (property_exists($event, 'date')) {
                    $event->date = $date->format('Y-m-d');
                }
                if (property_exists($event, 'time')) {
                    $event->time = $date->format('H:i:s');
                }
                $event->datetime = $date->format('Y-m-d H:i:s');
            } catch (\Throwable $e) {
                // Preserve existing response.
            }
        }
    }

    protected function normalizeJobApprovalListDates(object $data): void
    {
        foreach ($data as $items) {
            if (! is_array($items)) {
                continue;
            }

            foreach ($items as $job) {
                if (! is_object($job) ||
                    ($job->job_source ?? null) !== 'ats_jobs_only' ||
                    ($job->approval_type ?? null) !== 'job_approval' ||
                    ! isset($job->approval_card) ||
                    ($job->audit_log->module ?? null) !== 'job_approvals') {
                    continue;
                }

                foreach ($job->audit_log->activity_logs ?? [] as $event) {
                    if (! is_object($event) ||
                        empty($event->datetime) ||
                        ! is_string($event->datetime) ||
                        ! preg_match(
                            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
                            $event->datetime
                        )) {
                        continue;
                    }

                    try {
                        $date = Carbon::createFromFormat(
                            '!Y-m-d H:i:s',
                            $event->datetime,
                            'UTC'
                        )->setTimezone($this->timezone);

                        if (property_exists($event, 'date')) {
                            $event->date = $date->format('Y-m-d');
                        }

                        if (property_exists($event, 'time')) {
                            $event->time = $date->format('H:i:s');
                        }

                        $event->datetime = $date->format('Y-m-d H:i:s');
                    } catch (\Throwable $e) {
                        // Preserve existing response.
                    }
                }
            }
        }
    }

    protected function normalizeCvApprovalListDates(object $data): void
    {
        foreach ($data as $items) {
            if (! is_array($items)) {
                continue;
            }

            foreach ($items as $approval) {
                if (! is_object($approval) ||
    ! isset($approval->cv_approval_id, $approval->approval_card)) {
                    continue;
                }

                // Normalize reviewed_on from UTC to IST.
                if (isset($approval->reviewed_on) &&
                    is_object($approval->reviewed_on) &&
                    ! empty($approval->reviewed_on->datetime) &&
                    is_string($approval->reviewed_on->datetime) &&
                    preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $approval->reviewed_on->datetime)) {
                    try {
                        $date = Carbon::createFromFormat('!Y-m-d H:i:s', $approval->reviewed_on->datetime, 'UTC')
                            ->setTimezone($this->timezone);
                        if (property_exists($approval->reviewed_on, 'date')) {
                            $approval->reviewed_on->date = $date->format('d M Y');
                        }
                        if (property_exists($approval->reviewed_on, 'time')) {
                            $approval->reviewed_on->time = $date->format('h:i A');
                        }
                        $approval->reviewed_on->datetime = $date->format('Y-m-d H:i:s');
                    } catch (\Throwable $e) {
                        // Preserve existing response.
                    }
                }

                // Normalize CV approval audit timestamps from UTC to IST.
                foreach ($approval->audit_log->activity_logs ?? [] as $event) {
                    if (! is_object($event) || empty($event->datetime) ||
                        ! is_string($event->datetime) ||
                        ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $event->datetime)) {
                        continue;
                    }
                    try {
                        $date = Carbon::createFromFormat('!Y-m-d H:i:s', $event->datetime, 'UTC')
                            ->setTimezone($this->timezone);
                        if (property_exists($event, 'date')) {
                            $event->date = $date->format('Y-m-d');
                        }
                        if (property_exists($event, 'time')) {
                            $event->time = $date->format('H:i:s');
                        }
                        $event->datetime = $date->format('Y-m-d H:i:s');
                    } catch (\Throwable $e) {
                        // Preserve existing response.
                    }
                }
            }
        }
    }

    // Approval cards are independent of audit-log visibility.
    protected function normalizeDirectApprovalDates($node, string $action): void
    {
        if (! is_object($node) && ! is_array($node)) {
            return;
        }

        if (is_object($node) && isset($node->approval_card) && is_object($node->approval_card)) {
            $card = $node->approval_card;
            $controller = class_basename(explode('@', $action)[0]);
            if (isset($node->cv_approval_id)) {
                // Existing CV requested_at convention: legacy IST wall clock.
                // CV/WorkManage module conversion may already have handled this card.
                $alreadyHandled = ($controller === 'CvApprovalController' && property_exists($card, 'requested_at'))
                    || ($controller === 'WorkManageController' && property_exists($card, 'requested_at') && property_exists($card, 'reviewed_at'));
                if (! $alreadyHandled) {
                    $this->convertFields($card, ['requested_at'], $this->timezone);
                    $this->convertFields($card, ['reviewed_at'], 'UTC');
                }
            } elseif (
                ($node->approval_type ?? null) === 'job_approval'
                && in_array(
                    $node->job_source ?? null,
                    [
                        'ats_jobs_only',
                        'ats_posted_workassist_job',
                    ],
                    true
                )
            ) {
                // ATS job request time is already stored in IST.
                $this->convertFields(
                    $card,
                    ['requested_at'],
                    $this->timezone
                );

                // ATS-only job review dates are stored in IST.
                if (
                    ($node->job_source ?? null) === 'ats_jobs_only'
                ) {
                    $this->convertFields(
                        $card,
                        ['reviewed_at'],
                        $this->timezone
                    );
                }
                $this->convertFields($card, ['reviewed_at'], $this->timezone);
                if (isset($node->requested_on) && is_object($node->requested_on) &&
                    ! empty($card->requested_at) && is_string($card->requested_at)) {
                    try {
                        $date = Carbon::parse($card->requested_at, $this->timezone)->setTimezone($this->timezone);
                        if (property_exists($node->requested_on, 'date')) {
                            $node->requested_on->date = $date->format('Y-m-d h:i:s A');
                        }
                    } catch (\Throwable $e) {
                        // Preserve existing response.
                    }
                }
            }
        }

        foreach ($node as $key => $child) {
            if (in_array((string) $key, ['metadata', 'redirect_data', 'audit_history', 'activity_logs', 'changed_fields', 'audit_log'], true)) {
                continue;
            }
            if (is_object($child) || is_array($child)) {
                $this->normalizeDirectApprovalDates($child, $action);
            }
        }
    }

    protected function normalizeAdditionalDates(object $data): void
    {
        foreach ($data->activity_feed ?? [] as $activity) {
            if (! empty($activity->occurred_at) && property_exists($activity, 'occurred_at_ago')) {
                try {
                    $activity->occurred_at_ago = Carbon::parse($activity->occurred_at)->diffForHumans();
                } catch (\Throwable $e) {
                    // Preserve existing response.
                }
            }
        }

        foreach ($data->work_management->tasks ?? [] as $task) {
            foreach ($task->audit_history ?? [] as $event) {
                if (empty($event->datetime)) {
                    continue;
                }

                try {
                    $date = Carbon::createFromFormat('!Y-m-d H:i:s', $event->datetime, 'UTC')
                        ->setTimezone($this->timezone);

                    if (property_exists($event, 'date')) {
                        $event->date = $date->format('Y-m-d');
                    }

                    if (property_exists($event, 'time')) {
                        $event->time = $date->format('H:i:s');
                    }

                    $event->datetime = $date->format('Y-m-d H:i:s');
                } catch (\Throwable $e) {
                    // Preserve existing response.
                }
            }
        }
    }
}
