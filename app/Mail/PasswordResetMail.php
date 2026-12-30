<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email "Reset your password" con il link valido 60 minuti.
 */
class PasswordResetMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $user, public string $url)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Reset your Team Letizia password',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.auth.reset-password',
            with: [
                'customerName' => $this->user->name,
                'url' => $this->url,
                'minutes' => (int) config('auth.passwords.users.expire', 60),
            ],
        );
    }
}
