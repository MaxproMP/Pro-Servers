<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class SecurityAlertMail extends CorreoBase
{
    /** @param '2fa_activado'|'2fa_desactivado'|'nuevo_dispositivo' $evento */
    public function __construct(
        public string $nombre,
        public string $evento,
        public ?string $fecha = null,
        public ?string $ip = null,
        public ?string $dispositivo = null,
        public string $panelUrl = 'https://www.professional-servers.com.ar/index.html#perfil',
    ) {
    }

    public function envelope(): Envelope
    {
        return $this->sobre('Aviso de seguridad de tu cuenta · Professional Servers');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.security-alert');
    }
}
