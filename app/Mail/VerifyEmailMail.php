<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email "Confirm your email address" con il link firmato.
 */
class VerifyEmailMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $user, public string $url)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Confirm your email address for Team Letizia',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.auth.verify-email',
            with: [
                'customerName' => $this->user->name,
                'url' => $this->url,
                'hours' => \App\Services\EmailVerification::LINK_HOURS,
            ],
        );
    }
}