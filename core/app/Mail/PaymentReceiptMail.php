<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class PaymentReceiptMail extends CorreoBase
{
    /**
     * Comprobante de un plan o de créditos extra de Mine AI: la misma plantilla, solo cambia el texto.
     *
     * @param list<string> $incluye líneas de lo comprado (RAM, consultas, vencimiento...); solo se muestran las que se informan
     * @param bool $creditos compra de créditos extra: sin "Alojamiento…", con $cantidad, "Tu compra incluye" y $nota
     * @param string|null $precioArs total cobrado en pesos; $tasaArs y $fechaTasa, el tipo de cambio guardado en el pago
     */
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
        public bool $creditos = false,
        public ?string $cantidad = null,
        public ?string $precioArs = null,
        public ?string $tasaArs = null,
        public ?string $fechaTasa = null,
        public ?string $nota = null,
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
