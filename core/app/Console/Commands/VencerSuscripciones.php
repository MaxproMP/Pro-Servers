<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Cliente;
use App\Models\Suscripcion;
use App\Services\ActivadorPagos;
use App\Services\AuditLogService;
use App\Services\NodeClient;
use Illuminate\Console\Command;

/**
 * Vence las suscripciones activas cuya fecha (fecha_vencimiento o trial_ends_at) pasó hace más que el período de gracia
 * (SUSCRIPCION_GRACIA_DIAS, 3 por defecto): las pasa a `vencida` y congela los servidores de quien se queda sin ningún plan.
 * Congelar = detener los contenedores y bloquear su encendido; nunca se borran servidores ni datos.
 *
 * Idempotente: una suscripción ya vencida no vuelve a procesarse. Si el demonio no responde, la suscripción NO se marca
 * (el congelado se hace antes), así que la próxima corrida lo reintenta. Un cliente con otra suscripción todavía activa
 * (vigente o en gracia) conserva sus servidores. Las fechas nulas no vencen.
 */
final class VencerSuscripciones extends Command
{
    protected $signature = 'suscripciones:vencer {--dry-run : Muestra qué haría sin cambiar nada}';

    protected $description = 'Vence las suscripciones pasadas de fecha más la gracia y congela los servidores de quien se queda sin plan';

    public function handle(NodeClient $node, AuditLogService $audit): int
    {
        $simular = (bool) $this->option('dry-run');
        $gracia = max(0, (int) config('services.suscripciones.gracia_dias'));
        $corte = now()->subDays($gracia);

        $this->info(($simular ? 'SIMULACRO (no se cambia nada). ' : '')."Gracia: {$gracia} día(s). Corte: {$corte->toIso8601String()}");

        $porCliente = Suscripcion::query()
            ->where('estado', 'activa')
            ->where(fn ($q) => $q->where('fecha_vencimiento', '<', $corte)->orWhere('trial_ends_at', '<', $corte))
            ->with(['cliente' => fn ($q) => $q->withTrashed()])
            ->orderBy('id')
            ->get()
            ->groupBy('cliente_id');

        $vencidas = 0;
        $congelados = 0;
        $fallos = 0;

        foreach ($porCliente as $clienteId => $subs) {
            /** @var Cliente|null $cliente */
            $cliente = $subs->first()->cliente;
            $ids = $subs->pluck('id')->all();
            // Otra suscripción activa (vigente o todavía en gracia) mantiene al cliente con servicio: no se congela.
            $conserva = Suscripcion::where('cliente_id', $clienteId)->where('estado', 'activa')->whereNotIn('id', $ids)->exists();
            $congelar = ! $conserva && filled($cliente?->firebase_uid);

            $this->line(sprintf('  cliente #%d · suscripciones %s · %s', $clienteId, implode(',', $ids), $conserva ? 'conserva otra activa: no se congela' : ($congelar ? 'se congelan sus servidores' : 'sin servidores que congelar')));
            if ($simular) {
                $vencidas += count($ids);
                $congelados += $congelar ? 1 : 0;

                continue;
            }

            if ($congelar) {
                $r = $node->post('/api/admin/freeze', ['uid' => $cliente->firebase_uid, 'freeze' => true]);
                if (! $r['ok'] || ($r['data']['success'] ?? false) !== true) {
                    $fallos++;
                    $this->error("    no se pudo congelar al cliente #{$clienteId}: se reintenta en la próxima corrida.");
                    $this->auditar($audit, 'billing.servers.freeze_failed', $clienteId, ['suscripciones' => $ids, 'nodo' => $r['data']]);

                    continue;
                }
                $congelados++;
                $this->auditar($audit, 'billing.servers.frozen_by_expiry', $clienteId, ['suscripciones' => $ids, 'afectados' => $r['data']['afectados'] ?? 0]);
            }

            // Condicional: si alguien la cambió mientras tanto (renovación, compensación), no se pisa.
            foreach ($subs as $s) {
                $cambiadas = Suscripcion::whereKey($s->id)->where('estado', 'activa')->update(['estado' => 'vencida']);
                if ($cambiadas > 0) {
                    $vencidas++;
                    $this->auditar($audit, 'billing.subscription.expired', $clienteId, [
                        'suscripcion_id' => $s->id,
                        'plan_id' => $s->plan_id,
                        'vencio' => ($s->fecha_vencimiento ?? $s->trial_ends_at)?->toIso8601String(),
                        'gracia_dias' => $gracia,
                    ]);
                }
            }
            if (! $conserva) {
                Cliente::withTrashed()->whereKey($clienteId)->update(['plan_activo' => 'ninguno']);
            }
        }

        $this->info("Vencidas: {$vencidas} · clientes congelados: {$congelados} · fallos: {$fallos}");

        $fallosReembolso = $this->congelarReembolsadas($simular, $audit);

        return $fallos + $fallosReembolso > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Red de seguridad: suscripciones reembolsadas cuyos servidores no se pudieron congelar en el momento.
     * Idempotente (el demonio no toca lo que ya está congelado) y reintenta en cada corrida hasta que el demonio confirme.
     */
    private function congelarReembolsadas(bool $simular, AuditLogService $audit): int
    {
        $clientes = Suscripcion::where('estado', 'reembolsada')->whereNotNull('congelar_pendiente_desde')
            ->distinct()->orderBy('cliente_id')->pluck('cliente_id');
        $fallos = 0;
        foreach ($clientes as $clienteId) {
            $this->line(sprintf('  cliente #%d · reembolso pendiente de congelar', $clienteId));
            if ($simular) {
                continue;
            }
            $ok = app(ActivadorPagos::class)->congelarPorReembolso(Cliente::withTrashed()->find($clienteId));
            $fallos += $ok ? 0 : 1;
            $this->auditar($audit, $ok ? 'billing.servers.frozen_by_refund' : 'billing.servers.freeze_failed', (int) $clienteId, ['motivo' => 'reembolso']);
            if (! $ok) {
                $this->error("    no se pudo congelar al cliente #{$clienteId} (reembolso): se reintenta en la próxima corrida.");
            }
        }
        $this->info("Reembolsos pendientes de congelar: {$clientes->count()} · fallos: {$fallos}");

        // Descongelados por reembolso que fallaron al volver a pagar.
        $porDescongelar = Suscripcion::whereNotNull('descongelar_pendiente_desde')->distinct()->orderBy('cliente_id')->pluck('cliente_id');
        $fallosDescongelar = 0;
        foreach ($porDescongelar as $clienteId) {
            $this->line(sprintf('  cliente #%d · reembolso pendiente de descongelar', $clienteId));
            if ($simular) {
                continue;
            }
            $ok = app(ActivadorPagos::class)->descongelarPorReembolso(Cliente::withTrashed()->find($clienteId));
            $fallosDescongelar += $ok ? 0 : 1;
            $this->auditar($audit, $ok ? 'billing.servers.unfrozen_after_refund' : 'billing.servers.unfreeze_failed', (int) $clienteId, ['motivo' => 'reembolso']);
            if (! $ok) {
                $this->error("    no se pudo descongelar al cliente #{$clienteId} (reembolso): se reintenta en la próxima corrida.");
            }
        }
        $this->info("Reembolsos pendientes de descongelar: {$porDescongelar->count()} · fallos: {$fallosDescongelar}");

        return $fallos + $fallosDescongelar;
    }

    /** La auditoría (MongoDB) nunca interrumpe el vencimiento. */
    private function auditar(AuditLogService $audit, string $evento, int|string $clienteId, array $payload): void
    {
        try {
            $audit->record($evento, 'system', 'suscripciones:vencer', null, ['cliente_id' => $clienteId] + $payload);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
