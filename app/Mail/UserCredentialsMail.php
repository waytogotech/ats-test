<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class UserCredentialsMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $plainPassword,
        public string $loginUrl
    ) {
    }

    public function build()
    {
        $fullName = trim(
            $this->user->first_name . ' ' .
            ($this->user->middle_name ?? '') . ' ' .
            ($this->user->last_name ?? '')
        );

        return $this
            ->subject('Your Workassist ATS Login Credentials')
            ->view('emails.user-credentials-content', [
                'user' => $this->user,
                'fullName' => $fullName,
                'plainPassword' => $this->plainPassword,
                'loginUrl' => $this->loginUrl,
            ]);
    }
}