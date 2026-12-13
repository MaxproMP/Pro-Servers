<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\Controllers\CheckoutController;
use App\Models\Plan;

/** Lectura del catálogo de config/planes.php: precios, estado y specs de cada plan. */
final class Catalogo
{
    public const ESTADOS = ['publicado', 'solo_cotizar', 'oculto'];

    /** Datos de un plan del catálogo; null si no existe o tiene un estado inválido. */
    public static function plan(string $nombre): ?array
    {
        $p = config('planes.'.strtolower($nombre));
        if (! is_array($p) || ! in_array($p['estado'] ?? null, self::ESTADOS, true)) {
            return null;
        }

        return $p + ['nombre' => strtolower($nombre)];
    }

    /**
     * Se puede pagar: publicado, con precio mensual positivo y, si trae precios fijos por ciclo, todos válidos
     * (ciclo de CheckoutController::DESCUENTOS distinto de 1, monto numérico positivo). Uno inválido deja el plan sin vender.
     */
    public static function comprable(string $nombre): bool
    {
        $p = self::plan($nombre);
        if ($p === null || $p['estado'] !== 'publicado' || (float) ($p['precio_mensual'] ?? 0) <= 0) {
            return false;
        }
        $fijos = $p['precios'] ?? [];
        if (! is_array($fijos)) {
            return false;
        }
        foreach ($fijos as $ciclo => $usd) {
            if ($ciclo === 1 || ! isset(CheckoutController::DESCUENTOS[$ciclo]) || ! is_numeric($usd) || (float) $usd <= 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Total en USD del ciclo. Mensual: precio_mensual. Otro ciclo: el precio fijo de 'precios' si el plan lo trae;
     * si no, precio mensual x meses con el descuento del ciclo (anual: 20 %). Null si no se vende.
     */
    public static function precio(string $nombre, int $ciclo): ?float
    {
        if (! self::comprable($nombre) || ! isset(CheckoutController::DESCUENTOS[$ciclo])) {
            return null;
        }
        $p = self::plan($nombre);
        if ($ciclo !== 1 && isset($p['precios'][$ciclo])) {
            return round((float) $p['precios'][$ciclo], 2);
        }

        return round((float) $p['precio_mensual'] * $ciclo * (1 - CheckoutController::DESCUENTOS[$ciclo] / 100), 2);
    }

    public const FUNCIONES = ['archivos', 'compartir', 'prueba'];

    /** El plan incluye la función (archivos, compartir, prueba). Un plan desconocido u oculto no incluye nada. */
    public static function tieneFuncion(?string $nombre, string $funcion): bool
    {
        $p = $nombre === null ? null : self::plan($nombre);

        return $p !== null && $p['estado'] !== 'oculto' && (bool) ($p['funciones'][$funcion] ?? false);
    }

    /** Planes que se venden y ofrecen prueba gratis (hoy solo redstone). */
    public static function planesConPrueba(): array
    {
        return array_values(array_filter(array_map('strval', array_keys((array) config('planes'))),
            fn (string $n) => self::comprable($n) && self::tieneFuncion($n, 'prueba')));
    }

    /** Cupo mensual de consultas a Mine AI del plan (0 si no tiene). */
    public static function cupoIa(?string $nombre): int
    {
        $p = $nombre === null ? null : self::plan($nombre);

        return $p === null || $p['estado'] === 'oculto' ? 0 : max(0, (int) ($p['consultas_ia'] ?? 0));
    }

    /** Catálogo público: todo lo que no está oculto, con el total de cada ciclo calculado acá. */
    public static function publico(): array
    {
        $ids = Plan::pluck('id', 'nombre');
        $planes = [];
        foreach (array_keys((array) config('planes')) as $nombre) {
            $p = self::plan((string) $nombre);
            if ($p === null || $p['estado'] === 'oculto') {
                continue;
            }
            $venta = self::comprable($p['nombre']);
            // Lo que se vende necesita su fila en la tabla planes (la suscripción apunta a ella); lo que se cotiza, no.
            if ($venta && ! isset($ids[$p['nombre']])) {
                continue;
            }
            $entero = fn (string $k) => isset($p[$k]) ? (int) $p[$k] : null;
            $planes[] = [
                'id' => $ids[$p['nombre']] ?? null,
                'nombre' => $p['nombre'],
                'titulo' => (string) ($p['titulo'] ?? $p['nombre']),
                'estado' => $venta ? 'publicado' : 'solo_cotizar',
                'presupuesto' => ! $venta && (bool) ($p['presupuesto'] ?? false), // "Presupuesto a medida"
                'memoria_mb' => $entero('memoria_mb'),
                'cpu_cores' => $entero('cpu_cores'),
                'almacenamiento_gb' => $entero('almacenamiento_gb'),
                'max_jugadores' => $entero('max_jugadores'),
                // Créditos de Mine AI por mes (1 crédito = 1 consulta). Como el precio: un plan que no se vende no los publica.
                'consultas_ia' => $venta ? $entero('consultas_ia') : null,
                'funciones' => array_combine(self::FUNCIONES, array_map(fn (string $f) => self::tieneFuncion($p['nombre'], $f), self::FUNCIONES)),
                'precio_mensual' => $venta ? round((float) $p['precio_mensual'], 2) : null,
                'precios' => $venta ? array_map(fn (int $c) => self::precio($p['nombre'], $c), array_combine(array_keys(CheckoutController::DESCUENTOS), array_keys(CheckoutController::DESCUENTOS))) : null,
                // Total en pesos de cada ciclo con la misma función que cobra Mercado Pago (Cobro::montoArs); null sin tasa.
                'precios_ars' => $venta ? array_map(fn (int $c) => Cobro::montoArs((float) self::precio($p['nombre'], $c)), array_combine(array_keys(CheckoutController::DESCUENTOS), array_keys(CheckoutController::DESCUENTOS))) : null,
                'prueba' => $venta && self::tieneFuncion($p['nombre'], 'prueba'),
            ];
        }

        return $planes;
    }
}
