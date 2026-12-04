<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Zona de Hielo: aviso de que los archivos del servidor se eliminan (día 3 y día anterior a la eliminación). */
final class ZonaHieloAvisoMail extends CorreoBase
{
    public function __construct(
        public string $nombre,
        public string $servidor,
        public string $fechaEliminacion,
        public string $disponibleHasta,
        public bool $ultimo,
        public string $panelUrl,
    ) {
    }

    public function envelope(): Envelope
    {
        return $this->ultimo
            ? $this->sobre('Mañana se eliminan los archivos de tu servidor · Professional Servers')
            : $this->sobre('Tu servidor está suspendido: descargá tus archivos · Professional Servers');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.zona-hielo-aviso');
    }
}
