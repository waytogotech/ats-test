<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AtsDailyMisMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public array $report
    ) {
    }

    public function envelope(): Envelope
    {
        $reportDate =
            $this->report['report_date']
            ?? now()->subDay()->format('Y-m-d');

        return new Envelope(
            subject:
                'ATS Daily MIS | ' .
                \Carbon\Carbon::parse(
                    $reportDate
                )->format('d M Y')
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown:
                'emails.mis.daily',

            with: [
                'report' =>
                    $this->report,
            ]
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
