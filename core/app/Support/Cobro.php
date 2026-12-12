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

    /**
     * Total del ciclo en USD según config/planes.php (Catalogo::precio). Solo para planes que se venden.
     * Con $clienteId, si esa cuenta tiene un precio especial para el plan y ciclo (config/precios_cuenta.php), vale ese.
     */
    public static function montoUsd(Plan $plan, int $ciclo, ?int $clienteId = null): float
    {
        $publico = Catalogo::precio($plan->nombre, $ciclo)
            ?? throw new \DomainException("El plan {$plan->nombre} no se vende con ciclo {$ciclo}.");

        return self::precioCuenta($clienteId, $plan->nombre, $ciclo) ?? $publico;
    }

    /** Precio especial de una cuenta para un plan y ciclo; null si no tiene. */
    public static function precioCuenta(?int $clienteId, string $plan, int $ciclo): ?float
    {
        if ($clienteId === null) {
            return null;
        }
        $usd = config("precios_cuenta.{$clienteId}.".strtolower($plan).".{$ciclo}");

        return is_numeric($usd) && (float) $usd > 0 ? round((float) $usd, 2) : null;
    }

    /**
     * Precios especiales de una cuenta, solo de planes que se venden: [plan => [ciclo => ['usd' => x, 'ars' => y|null]]].
     */
    public static function preciosCuenta(?int $clienteId): array
    {
        $salida = [];
        foreach ((array) ($clienteId === null ? [] : config("precios_cuenta.{$clienteId}", [])) as $plan => $ciclos) {
            foreach ((array) $ciclos as $ciclo => $_) {
                if (Catalogo::precio((string) $plan, (int) $ciclo) === null) {
                    continue;
                }
                $usd = self::precioCuenta($clienteId, (string) $plan, (int) $ciclo);
                if ($usd !== null) {
                    $salida[strtolower((string) $plan)][(int) $ciclo] = ['usd' => $usd, 'ars' => self::montoArs($usd)];
                }
            }
        }

        return $salida;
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
