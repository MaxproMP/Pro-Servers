<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AccesoCompartido;
use App\Models\Cliente;
use App\Models\PermisosServidor;
use App\Services\NodeClient;
use Illuminate\Console\Command;

/**
 * Pasa a SQL Server a los invitados que el demonio guardaba en su archivo (acceso compartido anterior, sin permisos por persona).
 * Esos invitados tenían control total: se importan con todos los permisos delegables para no cortarles el acceso; el dueño los
 * puede recortar desde el panel. Es idempotente y no imprime correos ni usuarios, solo conteos.
 */
final class ImportarAccesosHeredados extends Command
{
    protected $signature = 'accesos:importar-heredados {--dry-run : Solo cuenta, no escribe}';

    protected $description = 'Importa a SQL Server los invitados del acceso compartido anterior (guardados por el demonio Node).';

    public function handle(NodeClient $node): int
    {
        $r = $node->get('/api/internal/miembros-heredados', [], 30);
        if (! $r['ok']) {
            $this->error('El demonio no respondió: no se importó nada.');

            return self::FAILURE;
        }

        $creados = $existentes = $sinCuenta = $topeado = 0;
        foreach ((array) ($r['data']['servidores'] ?? []) as $srv) {
            $dueno = Cliente::where('firebase_uid', (string) ($srv['duenoUid'] ?? ''))->first();
            foreach ((array) ($srv['miembros'] ?? []) as $m) {
                $invitado = Cliente::where('firebase_uid', (string) ($m['uid'] ?? ''))->first();
                if (! $dueno || ! $invitado) {
                    $sinCuenta++;

                    continue;
                }
                $id = (string) ($srv['serverId'] ?? '');
                if (AccesoCompartido::where('servidor_id', $id)->where('invitado_id', $invitado->id)->exists()) {
                    $existentes++;

                    continue;
                }
                if (AccesoCompartido::where('servidor_id', $id)->count() >= AccesoCompartido::MAX_POR_SERVIDOR) {
                    $topeado++;

                    continue;
                }
                if (! $this->option('dry-run')) {
                    AccesoCompartido::create(['servidor_id' => $id, 'invitado_id' => $invitado->id, 'creado_por_id' => $dueno->id, 'permisos' => PermisosServidor::DELEGABLES]);
                }
                $creados++;
            }
        }

        $this->info(($this->option('dry-run') ? '[simulación] ' : '')."importados: {$creados} · ya existían: {$existentes} · sin cuenta: {$sinCuenta} · sobre el tope de ".AccesoCompartido::MAX_POR_SERVIDOR.": {$topeado}");

        return self::SUCCESS;
    }
}
