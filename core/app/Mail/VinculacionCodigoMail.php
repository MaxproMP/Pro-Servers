<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class VinculacionCodigoMail extends CorreoBase
{
    public function __construct(
        public string $nombre,
        public string $codigo,
        public int $minutos = 10,
    ) {
    }

    public function envelope(): Envelope
    {
        return $this->sobre('Tu código para vincular Discord · Professional Servers');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.vinculacion-codigo');
    }
}
