<?php

declare(strict_types=1);

namespace App\Services;

/** Falla de una ceremonia WebAuthn. El mensaje es apto para mostrar; el motivo técnico va en $motivo (solo auditoría). */
final class PasskeyException extends \RuntimeException
{
    public function __construct(string $mensaje, public readonly string $motivo)
    {
        parent::__construct($mensaje);
    }
}
