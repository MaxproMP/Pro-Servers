<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class WelcomeMail extends CorreoBase
{
    public function __construct(
        public string $nombre,
        public ?string $plan = null,
        public string $panelUrl = 'https://www.professional-servers.com.ar/index.html',
    ) {
    }

    public function envelope(): Envelope
    {
        return $this->sobre('¡Bienvenido a Professional Servers!');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.welcome');
    }
}
