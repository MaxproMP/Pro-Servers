<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\CreditosMineAi;
use Illuminate\Console\Command;

/**
 * Vencimiento de los créditos extra de Mine AI en la base: lo que quede de cada lote vencido (por su fecha, o porque el
 * cliente ya no tiene suscripción vigente) pasa de "restante" a "vencidos". Mientras tanto ya no se usan: el descuento
 * filtra por fecha y por suscripción vigente; esto deja la base al día para el saldo y la contabilidad.
 */
final class VencerCreditosExtra extends Command
{
    protected $signature = 'mineai:vencer-extras {--dry-run : Muestra qué vencería sin cambiar nada}';

    protected $description = 'Vence los créditos extra de Mine AI al terminar el período del plan (o al cancelarse)';

    public function handle(CreditosMineAi $creditos): int
    {
        [$lotes, $consultas] = $creditos->vencerExtras((bool) $this->option('dry-run'));
        $this->info(($this->option('dry-run') ? 'SIMULACRO · ' : '')."Lotes vencidos: {$lotes} · consultas vencidas: {$consultas}");

        return self::SUCCESS;
    }
}
