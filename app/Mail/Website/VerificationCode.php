<?php

namespace App\Mail\Website;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class VerificationCode extends Mailable
{
    public function __construct(public string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Verifica tu acceso — Pirotecnia San Rafael');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.website.verification');
    }
}
