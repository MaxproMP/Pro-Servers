<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ZonaHielo;
use Illuminate\Console\Command;

/**
 * Borrado manual (uso interno) de los archivos de servidores en Zona de Hielo con la retención vencida.
 * Por defecto SIMULA: lista lo que se eliminaría. Con --aplicar elimina (solo archivos; nada comercial).
 * Como backend/scripts/migrar-projects-a-mongo.js:
 *   php artisan zonahielo:eliminar                        # simula
 *   php artisan zonahielo:eliminar --servidor=<id> --aplicar
 * Nunca elimina antes del plazo: el demonio lo vuelve a verificar.
 */
final class ZonaHieloEliminar extends Command
{
    protected $signature = 'zonahielo:eliminar {--servidor= : Solo este servidor} {--aplicar : Elimina de verdad (sin esto solo simula)}';

    protected $description = 'Elimina los archivos de servidores en Zona de Hielo con el plazo vencido (simula sin --aplicar)';

    public function handle(ZonaHielo $zona): int
    {
        $aplicar = (bool) $this->option('aplicar');
        $soloId = $this->option('servidor');
        $this->info($aplicar ? 'APLICAR: se eliminan archivos.' : 'SIMULACIÓN: no se elimina nada (usá --aplicar para ejecutar).');

        $servidores = $zona->congelados();
        if ($servidores === null) {
            $this->error('El demonio no respondió.');

            return self::FAILURE;
        }
        if ($soloId !== null) {
            $servidores = array_values(array_filter($servidores, fn (array $s) => $s['id'] === $soloId));
            if ($servidores === []) {
                $this->error("El servidor {$soloId} no está en Zona de Hielo.");

                return self::FAILURE;
            }
        }

        $candidatos = 0;
        $fallos = 0;
        foreach ($servidores as $srv) {
            $cliente = $zona->clienteSujeto($srv);
            $vence = ZonaHielo::fechaEliminacion((string) $srv['frozenAt']);
            if (! $cliente || ($accion = ZonaHielo::accion($srv)) === null || $accion['tipo'] !== 'eliminar') {
                $this->line(sprintf('  %s · no corresponde (%s)', $srv['id'], ! $cliente ? 'plan activo o congelado por el staff' : 'se elimina el '.$vence->format('d/m/Y')));

                continue;
            }
            $candidatos++;
            $this->line(sprintf('  %s · cliente #%d · congelado desde %s · %s', $srv['id'], $cliente->id, $srv['frozenAt'], $aplicar ? 'eliminando…' : 'se eliminaría'));
            if ($aplicar && ! $zona->eliminar($srv, $cliente, 'zonahielo:eliminar')) {
                $fallos++;
                $this->error('    no se pudo eliminar.');
            }
        }
        $this->info(($aplicar ? 'Eliminados: '.($candidatos - $fallos) : 'Se eliminarían: '.$candidatos)." · fallos: {$fallos}");

        return $fallos > 0 ? self::FAILURE : self::SUCCESS;
    }
}
