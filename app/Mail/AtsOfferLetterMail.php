<?php

namespace App\Mail;

use App\Models\Offer\AtsOffer;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class AtsOfferLetterMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public AtsOffer $offer,
        public string $candidateName
    ) {}

    public function build()
    {
        $mail = $this
            ->subject(
                $this->offer->email_subject
                ?: 'Employment Offer Letter'
            )
            ->view('emails.offer-letter', [
                'offer' => $this->offer,
                'candidateName' => $this->candidateName,
            ]);

        foreach ($this->offer->attachments as $attachment) {

            $path = $attachment->file_path;

            if (! Storage::disk('public')->exists($path)) {
                throw new RuntimeException(
                    'Offer attachment file not found.'
                );
            }

            $options = [
                'as' => $attachment->file_name,
            ];

            if (! empty($attachment->file_type)) {
                $options['mime'] = $attachment->file_type;
            }

            $mail->attachFromStorageDisk(
                'public',
                $path,
                $attachment->file_name,
                $options
            );
        }

        return $mail;
    }
}
