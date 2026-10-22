<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class VerifyEmailMail extends CorreoBase
{
    public function __construct(
        public string $nombre,
        public string $enlace,
        public ?string $fecha = null,
        public ?string $ip = null,
        public ?string $dispositivo = null,
    ) {
    }

    public function envelope(): Envelope
    {
        return $this->sobre('Verificá tu correo en Professional Servers');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.verify-email');
    }
}
