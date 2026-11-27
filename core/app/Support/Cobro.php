<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Plan;

/**
 * Montos del cobro calculados en un solo lugar: el checkout, la preferencia de Mercado Pago, su webhook,
 * la transferencia y Ualá usan exactamente estas funciones.
 */
final class Cobro
{
    /** Pesos por dólar (MP_TASA_ARS); null si no está configurada. */
    public static function tasa(): ?float
    {
        $t = (float) config('services.mercadopago.tasa_ars');

        return $t > 0 ? $t : null;
    }

    /** Total del ciclo en USD según config/planes.php (Catalogo::precio). Solo para planes que se venden. */
    public static function montoUsd(Plan $plan, int $ciclo): float
    {
        return Catalogo::precio($plan->nombre, $ciclo)
            ?? throw new \DomainException("El plan {$plan->nombre} no se vende con ciclo {$ciclo}.");
    }

    /** Monto en ARS que se cobra por un total en USD; null sin tasa. */
    public static function montoArs(float $montoUsd): ?float
    {
        $tasa = self::tasa();

        return $tasa === null ? null : round($montoUsd * $tasa, 2);
    }

    /** Dos montos en pesos son el mismo cobro (tolerancia de un centavo por redondeo). */
    public static function mismoMonto(float $a, float $b): bool
    {
        return abs($a - $b) < 0.01;
    }
}
