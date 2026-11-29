<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Plan;
use App\Support\Catalogo;
use Illuminate\Console\Command;

/**
 * Copia config/planes.php a la tabla planes: specs (límites de los contenedores), precio mensual (MRR del Panel Admin)
 * y visibilidad. Crea los planes nuevos; nunca borra filas (las suscripciones dependen de ellas).
 */
final class SincronizarPlanes extends Command
{
    protected $signature = 'planes:sincronizar {--dry-run : Mostrar los cambios sin guardarlos}';

    protected $description = 'Aplica el catálogo de config/planes.php a la tabla planes';

    public function handle(): int
    {
        $errores = 0;
        foreach (array_keys((array) config('planes')) as $nombre) {
            $c = Catalogo::plan((string) $nombre);
            // Un plan a cotizar sin specs (Enterprise) no tiene fila: nadie se suscribe a él desde el checkout.
            if ($c !== null && $c['estado'] === 'solo_cotizar' && ($c['memoria_mb'] ?? null) === null) {
                continue;
            }
            if ($c === null || (int) ($c['memoria_mb'] ?? 0) <= 0 || (int) ($c['cpu_cores'] ?? 0) <= 0 || (int) ($c['almacenamiento_gb'] ?? 0) <= 0
                || ($c['estado'] === 'publicado' && ! Catalogo::comprable((string) $nombre))) {
                $this->error("{$nombre}: datos inválidos en config/planes.php (estado, specs o precio).");
                $errores++;

                continue;
            }
            $datos = [
                'memoria_mb' => (int) $c['memoria_mb'],
                'cpu_cores' => (int) $c['cpu_cores'],
                'almacenamiento_gb' => (int) $c['almacenamiento_gb'],
                'max_jugadores' => $c['max_jugadores'] === null ? null : (int) $c['max_jugadores'],
                // Sin precio público (a cotizar) queda 0, que cumple el CHECK precio >= 0.
                'precio_mensual' => Catalogo::comprable((string) $nombre) ? round((float) $c['precio_mensual'], 2) : 0,
                'visible' => $c['estado'] !== 'oculto',
            ];
            $plan = Plan::firstOrNew(['nombre' => $c['nombre']]);
            $cambios = array_filter($datos, fn ($v, $k) => ! $plan->exists || $plan->getAttribute($k) != $v, ARRAY_FILTER_USE_BOTH);
            if (! $cambios) {
                continue;
            }
            $this->line(($plan->exists ? 'Actualiza ' : 'Crea ').$c['nombre'].': '.json_encode($cambios));
            if (! $this->option('dry-run')) {
                $plan->forceFill($datos)->save();
            }
        }

        return $errores ? self::FAILURE : self::SUCCESS;
    }
}
