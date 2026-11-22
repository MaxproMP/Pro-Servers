<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Idioma;
use App\Mail\PaymentReceiptMail;
use App\Models\Pago;
use App\Models\Suscripcion;
use App\Support\CorreoFormato;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Único camino para pasar un pago a "completado" y activar su suscripción.
 * Lo usan los webhooks verificados de las pasarelas y la confirmación manual desde el Panel Admin.
 */
final class ActivadorPagos
{
    public function __construct(private NodeClient $node) {}

    /** Idempotente: si el pago ya estaba completado no hace nada y devuelve false. */
    public function completar(Pago $pago, ?string $medio = null): bool
    {
        $activado = DB::transaction(function () use ($pago, $medio): bool {
            $p = Pago::whereKey($pago->getKey())->lockForUpdate()->firstOrFail();
            if ($p->estado === 'completado') {
                return false;
            }
            $p->update([
                'estado' => 'completado',
                'fecha_transaccion' => now(),
                'medio_pago' => $medio ?: $p->medio_pago,
            ]);
            $this->activarSuscripcion($p->suscripcion);

            return true;
        });

        if ($activado) {
            $s = $pago->suscripcion()->with(['cliente', 'plan'])->first();
            $this->aplicarLimites($s);
            $this->reanudarTrasVencimiento($s?->cliente);
            $this->enviarComprobante($pago->refresh(), $s);
        }

        return $activado;
    }

    /** Correo de factura al activar el plan. Un fallo de correo nunca revierte el pago ya acreditado. */
    private function enviarComprobante(Pago $pago, ?Suscripcion $s): void
    {
        $cliente = $s?->cliente;
        if (! $cliente?->email || ! $s->plan) {
            return;
        }
        $meses = (int) $s->ciclo_meses;
        // El webhook de la pasarela no trae idioma: se usa el que la cuenta eligió (columna idioma).
        $idioma = Idioma::de($cliente);
        try {
            Idioma::con($idioma, fn () => Mail::to($cliente->email)->locale($idioma)->send(new PaymentReceiptMail(
                nombre: (string) ($cliente->username ?: 'cliente'),
                factura: '#PS-'.str_pad((string) $pago->id, 6, '0', STR_PAD_LEFT),
                fecha: CorreoFormato::fecha($pago->fecha_transaccion),
                metodo: Idioma::t(ucfirst((string) ($pago->medio_pago ?: $pago->pasarela_pago))),
                plan: Idioma::t('Plan :nombre', [':nombre' => ucfirst($s->plan->nombre)]),
                precio: '$'.number_format((float) $pago->monto, 2, '.', '').' USD',
                periodo: Idioma::t($meses === 1 ? ':n mes' : ':n meses', [':n' => $meses]),
                incluye: array_values(array_filter([
                    $s->plan->memoria_mb ? Idioma::t(':n GB de RAM', [':n' => $s->plan->memoria_mb / 1024]) : null,
                    $s->plan->cpu_cores ? Idioma::t(':n vCPU', [':n' => $s->plan->cpu_cores]) : null,
                    $s->plan->almacenamiento_gb ? Idioma::t(':n GB de disco', [':n' => $s->plan->almacenamiento_gb]) : null,
                ])),
            )));
        } catch (\Throwable $e) {
            Log::warning('No se pudo enviar el comprobante de pago', ['pago' => $pago->id, 'error' => $e->getMessage()]);
        }
    }

    /** Activa (o renueva) la suscripción por su ciclo y da de baja pruebas que quedaran abiertas. */
    public function activarSuscripcion(Suscripcion $s): void
    {
        $meses = max(1, (int) $s->ciclo_meses);
        // Renovación: si todavía estaba vigente, el ciclo nuevo se suma al vencimiento actual.
        $base = $s->estado === 'activa' && $s->fecha_vencimiento?->isFuture() ? $s->fecha_vencimiento->copy() : now();

        $s->update([
            'estado' => 'activa',
            'fecha_inicio' => $s->fecha_inicio ?? now(),
            'fecha_vencimiento' => $base->addMonths($meses),
            'trial_ends_at' => null,
        ]);

        Suscripcion::where('cliente_id', $s->cliente_id)->whereKeyNot($s->getKey())
            ->whereNotNull('trial_ends_at')->where('estado', 'activa')
            ->update(['estado' => 'reemplazada']);

        $s->cliente?->update(['plan_activo' => $s->plan?->nombre ?? 'ninguno']);
    }

    /**
     * Quien renueva después de que suscripciones:vencer congelara sus servidores los recupera al activarse el plan nuevo.
     * Solo si tiene suscripciones `vencida` (o `$forzar`, cuando la que acaba de revivirse era la vencida) y su cuenta no está
     * en Zona de Hielo (eso lo decide el staff). Si el demonio no responde se avisa por log y quedan marcadas para reintentar.
     */
    public function reanudarTrasVencimiento(?\App\Models\Cliente $cliente, bool $forzar = false): void
    {
        if (! $cliente?->firebase_uid || $cliente->estado === 'congelado') {
            return;
        }
        $vencidas = Suscripcion::where('cliente_id', $cliente->id)->where('estado', 'vencida');
        if (! $forzar && ! (clone $vencidas)->exists()) {
            return;
        }
        $r = $this->node->post('/api/admin/freeze', ['uid' => $cliente->firebase_uid, 'freeze' => false]);
        if (! $r['ok'] || ($r['data']['success'] ?? false) !== true) {
            report(new \RuntimeException('No se pudieron reanudar los servidores tras renovar: '.json_encode($r['data'])));

            return;
        }
        $vencidas->update(['estado' => 'reemplazada']);
    }

    /** Los contenedores existentes del cliente pasan a los límites del plan pagado. */
    public function aplicarLimites(?Suscripcion $s): void
    {
        if (! $s?->cliente?->firebase_uid || ! $s->plan) {
            return;
        }
        $r = $this->node->post('/api/admin/apply-limits', ['uid' => $s->cliente->firebase_uid, 'plan' => [
            'nombre' => $s->plan->nombre,
            'memoria_mb' => (int) $s->plan->memoria_mb,
            'cpu_cores' => (int) $s->plan->cpu_cores,
            'almacenamiento_gb' => (int) $s->plan->almacenamiento_gb,
            'max_jugadores' => $s->plan->max_jugadores === null ? null : (int) $s->plan->max_jugadores,
        ]]);
        if (! $r['ok']) {
            report(new \RuntimeException('No se pudieron aplicar límites tras el pago: '.json_encode($r['data'])));
        }
    }
}
