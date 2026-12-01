<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Aviso interno de un pedido de presupuesto (va al equipo, en español). Responder le escribe al cliente. */
final class PresupuestoMail extends CorreoBase
{
    public function __construct(
        public string $plan,
        public string $mensaje,
        public int $clienteId,
        public string $usuario,
        public string $correoCliente,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Pedido de presupuesto · {$this->plan} · PS-".str_pad((string) $this->clienteId, 6, '0', STR_PAD_LEFT),
            replyTo: $this->correoCliente !== '' ? [new Address($this->correoCliente)] : [],
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.presupuesto');
    }
}
