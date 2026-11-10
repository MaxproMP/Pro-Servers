<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\Idioma;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;

abstract class CorreoBase extends Mailable
{
    /** El asunto sale en el idioma del destinatario ($this->locale, que fija ->locale() al enviar). */
    protected function sobre(string $asunto, array $reemplazos = []): Envelope
    {
        return new Envelope(
            subject: Idioma::t($asunto, $reemplazos, $this->locale),
            replyTo: [new Address((string) config('mail.reply_to.address'), (string) config('mail.reply_to.name'))],
        );
    }
}
