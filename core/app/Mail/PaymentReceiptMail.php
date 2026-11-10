<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class PaymentReceiptMail extends CorreoBase
{
    /** @param list<string> $incluye líneas del plan (RAM, jugadores, etc.); solo se muestran las que se informan */
    public function __construct(
        public string $nombre,
        public string $factura,
        public string $fecha,
        public string $metodo,
        public string $plan,
        public string $precio,
        public ?string $ultimos4 = null,
        public ?string $periodo = null,
        public array $incluye = [],
        public string $panelUrl = 'https://www.professional-servers.com.ar/index.html',
    ) {
    }

    public function envelope(): Envelope
    {
        return $this->sobre('Comprobante de pago :factura · Professional Servers', [':factura' => $this->factura]);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.invoice-paid');
    }
}
