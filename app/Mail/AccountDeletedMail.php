<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Conferma della cancellazione dell'account (l'utente non esiste più: si passa solo il nome).
 */
class AccountDeletedMail extends Mailable
{
    use Queueable;

    public function __construct(public string $customerName)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your Team Letizia account has been deleted',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.auth.account-deleted',
            with: [
                'customerName' => $this->customerName,
            ],
        );
    }
}