<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Enlace de un solo uso para recuperar el acceso cuando se perdió el 2FA. */
final class Recuperacion2faMail extends CorreoBase
{
    public function __construct(
        public string $nombre,
        public string $enlace,
        public int $minutos,
        public bool $pidioSoporte = false,
    ) {
    }

    public function envelope(): Envelope
    {
        return $this->sobre('ProServers: enlace para recuperar tu verificación en dos pasos');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.recuperacion-2fa');
    }
}
