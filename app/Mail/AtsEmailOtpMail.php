<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class AtsEmailOtpMail extends Mailable
{
    public $details;

    public function __construct($details)
    {
        $this->details = $details;
    }

    public function build()
    {
        return $this->subject('Welcome to Workassist Ats System: Secure Your Account')
            ->view('emails.OTP');
    }
}
