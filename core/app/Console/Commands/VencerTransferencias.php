<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Pago;
use App\Models\Suscripcion;
use App\Services\AuditLogService;
use Illuminate\Console\Command;

/**
 * Pedidos por transferencia que pasaron su vencimiento sin confirmar: el pago queda "vencido" y su suscripción
 * pendiente pasa a "cancelada". No activa ni congela nada. Acreditarlo después exige una acción explícita del staff.
 */
final class VencerTransferencias extends Command
{
    protected $signature = 'pagos:vencer-transferencias {--dry-run : Muestra qué haría sin cambiar nada}';

    protected $description = 'Marca como vencidos los pagos por transferencia no confirmados dentro de su plazo';

    public function handle(AuditLogService $audit): int
    {
        $vencidos = Pago::where('pasarela_pago', 'transferencia')->where('estado', 'pendiente')
            ->whereNotNull('vence_at')->where('vence_at', '<', now())->orderBy('id')->get();

        foreach ($vencidos as $p) {
            $this->line(sprintf('  pago #%d · %s · venció %s', $p->id, $p->transaccion_id, $p->vence_at->toIso8601String()));
            if ($this->option('dry-run')) {
                continue;
            }
            // Condicional: si el staff lo confirmó mientras tanto, no se pisa.
            if (Pago::whereKey($p->id)->where('estado', 'pendiente')->update(['estado' => 'vencido']) > 0) {
                Suscripcion::whereKey($p->suscripcion_id)->where('estado', 'pendiente')->update(['estado' => 'cancelada']);
                rescue(fn () => $audit->record('billing.transfer.expired', 'sistema', (string) $p->id, null, ['transaccion_id' => $p->transaccion_id]), report: true);
            }
        }
        $this->info(($this->option('dry-run') ? 'SIMULACRO · ' : '')."Transferencias vencidas: {$vencidos->count()}");

        return self::SUCCESS;
    }
}
