<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;

abstract class CorreoBase extends Mailable
{
    protected function sobre(string $asunto): Envelope
    {
        return new Envelope(
            subject: $asunto,
            replyTo: [new Address((string) config('mail.reply_to.address'), (string) config('mail.reply_to.name'))],
        );
    }
}
