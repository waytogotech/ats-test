<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AtsEmailApprovalMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public array $approvalData,
        public string $resumePath,
        public string $resumeName
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->approvalData['subject'],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ats-email-approval',
            with: [
                'data' => $this->approvalData,
            ],
        );
    }

    public function attachments(): array
    {
        return [
            Attachment::fromPath($this->resumePath)
                ->as($this->resumeName),
        ];
    }
}
