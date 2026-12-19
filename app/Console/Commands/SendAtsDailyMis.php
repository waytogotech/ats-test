<?php

namespace App\Console\Commands;

use App\Mail\AtsDailyMisMail;
use App\Models\AtsDailyMisReport;
use App\Services\Mis\AtsDailyMisService;
use App\Services\Mis\AtsMisRecipientService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendAtsDailyMis extends Command
{
    protected $signature =
        'ats:send-daily-mis
        {--date= : Report date in Y-m-d format}
        {--organization= : Organization ID}
        {--force : Regenerate and resend an already generated/sent report}';

    protected $description =
        'Generate and send the daily ATS MIS report to active super admins and configured MIS recipients.';

    public function handle(
        AtsDailyMisService $misService,
        AtsMisRecipientService $recipientService
    ): int {
        try {

            /*
            |--------------------------------------------------------------------------
            | Validate / Resolve Organization
            |--------------------------------------------------------------------------
            */

            $organizationId =
                $this->option(
                    'organization'
                );

            if (
                $organizationId === null
                ||
                $organizationId === ''
            ) {
                $this->error(
                    'Organization ID is required. Use --organization=1'
                );

                return self::FAILURE;
            }

            if (
                ! is_numeric(
                    $organizationId
                )
                ||
                (int) $organizationId <= 0
            ) {
                $this->error(
                    'Organization ID must be a valid positive integer.'
                );

                return self::FAILURE;
            }

            $organizationId =
                (int) $organizationId;

            /*
            |--------------------------------------------------------------------------
            | Validate / Resolve Report Date
            |--------------------------------------------------------------------------
            |
            | If --date is not provided, generate today's MIS.
            | This is required because scheduler runs every day at 11:59 PM.
            |
            |--------------------------------------------------------------------------
            */

            $timezone =
                config(
                    'app.timezone',
                    'Asia/Kolkata'
                );

            $dateOption =
                $this->option(
                    'date'
                );

            if (
                $dateOption !== null
                &&
                $dateOption !== ''
            ) {
                try {
                    $parsedDate =
                        Carbon::createFromFormat(
                            'Y-m-d',
                            $dateOption,
                            $timezone
                        );

                    if (
                        ! $parsedDate
                        ||
                        $parsedDate->format(
                            'Y-m-d'
                        ) !== $dateOption
                    ) {
                        throw new \Exception(
                            'Invalid date format.'
                        );
                    }

                    $reportDate =
                        $parsedDate->format(
                            'Y-m-d'
                        );

                } catch (\Throwable $e) {
                    $this->error(
                        'Invalid --date value. Use Y-m-d, for example --date=2026-10-05'
                    );

                    return self::FAILURE;
                }

            } else {
                $reportDate =
                    now(
                        $timezone
                    )
                        ->format(
                            'Y-m-d'
                        );
            }

            /*
            |--------------------------------------------------------------------------
            | Existing Report
            |--------------------------------------------------------------------------
            */

            $existingReport =
                AtsDailyMisReport::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->whereDate(
                        'report_date',
                        $reportDate
                    )
                    ->first();

            if (
                $existingReport
                &&
                $existingReport->status ===
                    'sent'
                &&
                ! $this->option(
                    'force'
                )
            ) {
                $this->warn(
                    'MIS for ' .
                    $reportDate .
                    ' has already been sent for organization ' .
                    $organizationId .
                    '. Use --force to resend.'
                );

                return self::SUCCESS;
            }

            /*
            |--------------------------------------------------------------------------
            | Generate Accurate MIS
            |--------------------------------------------------------------------------
            */

            $this->info(
                'Generating ATS MIS for ' .
                $reportDate .
                '...'
            );

            $metrics =
                $misService->generate(
                    organizationId:
                        $organizationId,

                    reportDate:
                        $reportDate
                );

            /*
            |--------------------------------------------------------------------------
            | Resolve Recipients
            |--------------------------------------------------------------------------
            |
            | Active Super Admins
            | +
            | Active ats_mis_report_recipients
            |
            |--------------------------------------------------------------------------
            */

            $recipients =
                $recipientService->resolve(
                    $organizationId
                );

            if (
                empty(
                    $recipients
                )
            ) {
                AtsDailyMisReport::query()
                    ->updateOrCreate(
                        [
                            'organization_id' =>
                                $organizationId,

                            'report_date' =>
                                $reportDate,
                        ],
                        [
                            'from_datetime' =>
                                $metrics[
                                    'from_datetime'
                                ],

                            'to_datetime' =>
                                $metrics[
                                    'to_datetime'
                                ],

                            'metrics' =>
                                $metrics,

                            'recipients' =>
                                [],

                            'status' =>
                                'failed',

                            'generated_at' =>
                                now(
                                    $timezone
                                ),

                            'sent_at' =>
                                null,

                            'error_message' =>
                                'No active MIS recipients found.',
                        ]
                    );

                $this->error(
                    'No active MIS recipients found.'
                );

                return self::FAILURE;
            }

            /*
            |--------------------------------------------------------------------------
            | Save Generated Snapshot Before Sending
            |--------------------------------------------------------------------------
            */

            $report =
                AtsDailyMisReport::query()
                    ->updateOrCreate(
                        [
                            'organization_id' =>
                                $organizationId,

                            'report_date' =>
                                $reportDate,
                        ],
                        [
                            'from_datetime' =>
                                $metrics[
                                    'from_datetime'
                                ],

                            'to_datetime' =>
                                $metrics[
                                    'to_datetime'
                                ],

                            'metrics' =>
                                $metrics,

                            'recipients' =>
                                $recipients,

                            'status' =>
                                'generated',

                            'generated_at' =>
                                now(
                                    $timezone
                                ),

                            'sent_at' =>
                                null,

                            'error_message' =>
                                null,
                        ]
                    );

            /*
            |--------------------------------------------------------------------------
            | Send Individually
            |--------------------------------------------------------------------------
            */

            $sentEmails = [];
            $failedEmails = [];

            foreach (
                $recipients
                as $email
            ) {
                try {
                    Mail::to(
                        $email
                    )->send(
                        new AtsDailyMisMail(
                            $metrics
                        )
                    );

                    $sentEmails[] =
                        $email;

                    $this->line(
                        'Sent: ' .
                        $email
                    );

                } catch (\Throwable $mailException) {

                    $failedEmails[] = [
                        'email' =>
                            $email,

                        'error' =>
                            $mailException->getMessage(),
                    ];

                    Log::error(
                        'ATS daily MIS recipient mail failed.',
                        [
                            'organization_id' =>
                                $organizationId,

                            'report_date' =>
                                $reportDate,

                            'email' =>
                                $email,

                            'message' =>
                                $mailException->getMessage(),

                            'line' =>
                                $mailException->getLine(),

                            'file' =>
                                $mailException->getFile(),
                        ]
                    );

                    $this->error(
                        'Failed: ' .
                        $email .
                        ' | ' .
                        $mailException->getMessage()
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Final Report Status
            |--------------------------------------------------------------------------
            */

            if (
                ! empty(
                    $sentEmails
                )
                &&
                empty(
                    $failedEmails
                )
            ) {
                $status =
                    'sent';

                $sentAt =
                    now(
                        $timezone
                    );

                $errorMessage =
                    null;

            } elseif (
                ! empty(
                    $sentEmails
                )
            ) {
                $status =
                    'partial';

                $sentAt =
                    now(
                        $timezone
                    );

                $errorMessage =
                    json_encode(
                        $failedEmails,
                        JSON_UNESCAPED_UNICODE
                        |
                        JSON_UNESCAPED_SLASHES
                    );

            } else {
                $status =
                    'failed';

                $sentAt =
                    null;

                $errorMessage =
                    json_encode(
                        $failedEmails,
                        JSON_UNESCAPED_UNICODE
                        |
                        JSON_UNESCAPED_SLASHES
                    );
            }

            $report->update([
                'recipients' =>
                    $recipients,

                'status' =>
                    $status,

                'sent_at' =>
                    $sentAt,

                'error_message' =>
                    $errorMessage,
            ]);

            /*
            |--------------------------------------------------------------------------
            | Console Summary
            |--------------------------------------------------------------------------
            */

            $this->newLine();

            $this->info(
                'ATS Daily MIS completed.'
            );

            $this->line(
                'Organization: ' .
                $organizationId
            );

            $this->line(
                'Report Date: ' .
                $reportDate
            );

            $this->line(
                'Recipients: ' .
                count(
                    $recipients
                )
            );

            $this->line(
                'Sent: ' .
                count(
                    $sentEmails
                )
            );

            $this->line(
                'Failed: ' .
                count(
                    $failedEmails
                )
            );

            $this->line(
                'Status: ' .
                $status
            );

            return $status ===
                'failed'
                    ? self::FAILURE
                    : self::SUCCESS;

        } catch (\Throwable $e) {

            Log::error(
                'ATS daily MIS command failed.',
                [
                    'organization_id' =>
                        $this->option(
                            'organization'
                        ),

                    'report_date' =>
                        $this->option(
                            'date'
                        ),

                    'message' =>
                        $e->getMessage(),

                    'line' =>
                        $e->getLine(),

                    'file' =>
                        $e->getFile(),
                ]
            );

            $this->error(
                'ATS Daily MIS failed: ' .
                $e->getMessage()
            );

            return self::FAILURE;
        }
    }
}
