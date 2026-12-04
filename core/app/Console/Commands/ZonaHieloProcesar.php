<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ZonaHielo;
use Illuminate\Console\Command;

/**
 * Zona de Hielo, una vez por día: avisa por correo el día 3 de suspensión y el día anterior a la eliminación, y al cumplir
 * ZONA_HIELO_DIAS_RETENCION días elimina solo los archivos del servidor (el registro queda "eliminado" y el evento en
 * audit_events). Nunca borra datos comerciales. Idempotente: cada aviso sale una vez y el demonio verifica el plazo de nuevo.
 */
final class ZonaHieloProcesar extends Command
{
    protected $signature = 'zonahielo:procesar {--dry-run : Muestra qué haría sin mandar correos ni eliminar nada}';

    protected $description = 'Zona de Hielo: avisos por correo y eliminación de archivos al vencer la retención';

    public function handle(ZonaHielo $zona): int
    {
        $simular = (bool) $this->option('dry-run');
        $this->info(($simular ? 'SIMULACRO (no se cambia nada). ' : '').'Retención: '.ZonaHielo::dias().' día(s).');

        $servidores = $zona->congelados();
        if ($servidores === null) {
            $this->error('El demonio no respondió: se reintenta en la próxima corrida.');

            return self::FAILURE;
        }

        $fallos = 0;
        foreach ($servidores as $srv) {
            $cliente = $zona->clienteSujeto($srv);
            $accion = $cliente ? ZonaHielo::accion($srv) : null;
            $dia = ZonaHielo::diaDeSuspension((string) $srv['frozenAt']);
            $this->line(sprintf('  servidor %s · día %d · %s', $srv['id'], $dia, ! $cliente ? 'no aplica (plan activo o congelado por el staff)' : ($accion['tipo'] ?? 'nada que hacer hoy')));
            if ($simular || ! $accion) {
                continue;
            }
            $ok = $accion['tipo'] === 'eliminar'
                ? $zona->eliminar($srv, $cliente, 'zonahielo:procesar')
                : ($cliente->trashed() || $zona->avisar($srv, $cliente, $accion['dia'], $accion['ultimo']));
            if (! $ok) {
                $fallos++;
                $this->error("    falló ({$accion['tipo']}): se reintenta en la próxima corrida.");
            }
        }
        $this->info("Servidores en Zona de Hielo: ".count($servidores)." · fallos: {$fallos}");

        return $fallos > 0 ? self::FAILURE : self::SUCCESS;
    }
}
