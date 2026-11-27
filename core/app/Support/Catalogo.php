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

    /** Se puede pagar: publicado y con precio mensual y anual positivos. */
    public static function comprable(string $nombre): bool
    {
        $p = self::plan($nombre);

        return $p !== null && $p['estado'] === 'publicado'
            && (float) ($p['precio_mensual'] ?? 0) > 0 && (float) ($p['precio_anual'] ?? 0) > 0;
    }

    /** Total en USD del ciclo: anual = precio_anual; el resto, precio mensual con el descuento del ciclo. Null si no se vende. */
    public static function precio(string $nombre, int $ciclo): ?float
    {
        if (! self::comprable($nombre) || ! isset(CheckoutController::DESCUENTOS[$ciclo])) {
            return null;
        }
        $p = self::plan($nombre);

        return $ciclo === 12
            ? round((float) $p['precio_anual'], 2)
            : round((float) $p['precio_mensual'] * $ciclo * (1 - CheckoutController::DESCUENTOS[$ciclo] / 100), 2);
    }

    /** Catálogo público: todo lo que no está oculto, con el total de cada ciclo calculado acá. */
    public static function publico(): array
    {
        $ids = Plan::pluck('id', 'nombre');
        $prueba = (array) config('services.trial.planes');
        $planes = [];
        foreach (array_keys((array) config('planes')) as $nombre) {
            $p = self::plan((string) $nombre);
            if ($p === null || $p['estado'] === 'oculto' || ! isset($ids[$p['nombre']])) {
                continue;
            }
            $venta = self::comprable($p['nombre']);
            $planes[] = [
                'id' => $ids[$p['nombre']],
                'nombre' => $p['nombre'],
                'titulo' => (string) ($p['titulo'] ?? $p['nombre']),
                'estado' => $venta ? 'publicado' : 'solo_cotizar',
                'memoria_mb' => (int) $p['memoria_mb'],
                'cpu_cores' => (int) $p['cpu_cores'],
                'almacenamiento_gb' => (int) $p['almacenamiento_gb'],
                'max_jugadores' => $p['max_jugadores'] === null ? null : (int) $p['max_jugadores'],
                'precio_mensual' => $venta ? round((float) $p['precio_mensual'], 2) : null,
                'precios' => $venta ? array_map(fn (int $c) => self::precio($p['nombre'], $c), array_combine(array_keys(CheckoutController::DESCUENTOS), array_keys(CheckoutController::DESCUENTOS))) : null,
                'prueba' => $venta && in_array($p['nombre'], $prueba, true),
            ];
        }

        return $planes;
    }
}
