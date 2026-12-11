<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Support\Idioma;
use App\Models\AuditoriaReembolso;
use App\Models\Pago;
use App\Models\Suscripcion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class AccountingController extends AdminController
{
    public function summary(): JsonResponse
    {
        $completados = Pago::where('estado', 'completado');
        $activas = Suscripcion::pagas()->whereHas('cliente')->with('plan')->get();
        $procesados = AuditoriaReembolso::where('estado_auditoria', 'procesado');

        $mes = Pago::where('estado', 'completado')
            ->whereRaw('COALESCE(fecha_transaccion, created_at) >= ?', [now()->startOfMonth()])->sum('monto');

        $libro = Pago::with(['suscripcion.cliente', 'suscripcion.plan'])->orderByDesc('id')->limit(500)->get()
            ->map(fn (Pago $p) => [
                'id' => $p->id,
                'fecha' => ($p->fecha_transaccion ?? $p->created_at)?->toIso8601String(),
                'cliente' => $p->suscripcion?->cliente ? ['id' => $p->suscripcion->cliente->id, 'username' => $p->suscripcion->cliente->username, 'email' => $p->suscripcion->cliente->email] : null,
                'plan' => $p->suscripcion?->plan?->nombre,
                'suscripcion_id' => $p->suscripcion_id,
                'pasarela_pago' => $p->pasarela_pago,
                'medio_pago' => $p->medio_pago,
                'estado' => $p->estado,
                'monto' => (float) $p->monto,
                'monto_ars' => $p->monto_ars === null ? null : (float) $p->monto_ars,
                'vence_at' => $p->vence_at?->toIso8601String(),
                'transaccion_id' => $p->transaccion_id,
            ]);

        $reembolsos = AuditoriaReembolso::orderByDesc('id')->limit(200)->get()
            ->map(fn (AuditoriaReembolso $r) => ['id' => $r->id, 'pago_id' => $r->pago_id, 'cliente_id' => $r->cliente_id, 'motivo' => $r->motivo_solicitud, 'monto' => (float) $r->monto_devuelto, 'estado' => $r->estado_auditoria, 'fecha' => $r->created_at?->toIso8601String()]);

        return response()->json([
            'success' => true,
            'kpis' => [
                'ingresos_totales' => round((float) $completados->sum('monto'), 2),
                'mrr' => round($activas->sum(fn (Suscripcion $s) => (float) ($s->plan->precio_mensual ?? 0)), 2),
                'facturado_mes' => round((float) $mes, 2),
                'total_reembolsado' => round((float) $procesados->sum('monto_devuelto'), 2),
                'ticket_promedio' => round((float) (Pago::where('estado', 'completado')->avg('monto') ?? 0), 2),
                'suscripciones_activas' => $activas->count(),
            ],
            'pagos' => $libro,
            'reembolsos' => $reembolsos,
        ]);
    }

    /** Pago manual / compensación económica. Siempre cuelga de una suscripción (3FN). */
    public function payment(Request $request): JsonResponse
    {
        $data = $request->validate([
            'suscripcion_id' => 'required|integer|exists:suscripciones,id',
            'monto' => 'required|numeric|gt:0|max:99999999',
            'medio_pago' => ['required', Rule::in(['transferencia', 'tarjeta', 'saldo', 'efectivo'])],
            'nota' => 'nullable|string|max:200',
        ]);

        $pago = Pago::create([
            'suscripcion_id' => $data['suscripcion_id'],
            'monto' => $data['monto'],
            'pasarela_pago' => 'manual',
            'medio_pago' => $data['medio_pago'],
            'transaccion_id' => 'MAN-' . Str::upper(Str::random(12)),
            'estado' => 'completado',
            'fecha_transaccion' => now(),
        ]);
        // El pago manual activa (o renueva) la suscripción igual que un webhook verificado.
        $activador = app(\App\Services\ActivadorPagos::class);
        $sub = $pago->suscripcion()->with(['cliente', 'plan'])->first();
        $activador->activarSuscripcion($sub);
        $activador->aplicarLimites($sub->fresh(['cliente', 'plan']));
        $this->auditar('admin.payment_manual', null, ['pago_id' => $pago->id, 'monto' => $data['monto'], 'nota' => $data['nota'] ?? null]);

        return response()->json(['success' => true, 'pago_id' => $pago->id], 201);
    }

    /** Confirma un pago pendiente (asistido o de pasarela) tras verificar el cobro en la consola del medio. */
    public function confirm(Request $request, \App\Services\ActivadorPagos $activador): JsonResponse
    {
        $data = $request->validate([
            'pago_id' => 'required|integer|exists:pagos,id',
            'medio_pago' => ['required', Rule::in(['transferencia', 'tarjeta', 'saldo', 'efectivo'])],
            'nota' => 'nullable|string|max:200',
            'forzar_vencido' => 'sometimes|boolean',
        ]);
        $pago = Pago::with('suscripcion')->findOrFail($data['pago_id']);
        if (! in_array($pago->estado, ['pendiente', 'vencido'], true)) {
            return response()->json(['error' => 'Solo se confirman pagos pendientes.'], 422);
        }
        // Nadie confirma su propio cobro, ni siquiera el staff.
        if ((int) $pago->suscripcion?->cliente_id === (int) $this->actor()->id) {
            return response()->json(['error' => 'No podés confirmar un pago de tu propia cuenta.'], 403);
        }
        $vencido = $pago->estado === 'vencido' || ($pago->vence_at !== null && $pago->vence_at->isPast());
        $forzar = (bool) ($data['forzar_vencido'] ?? false);
        if ($vencido && ! $forzar) {
            return response()->json(['error' => 'El pago está vencido. Para acreditarlo igual, confirmá de nuevo marcando "acreditar aunque esté vencido".', 'vencido' => true], 409);
        }

        $activado = $activador->completar($pago, $data['medio_pago'], $vencido && $forzar, (int) $this->actor()->id);
        $this->auditar($activado ? 'admin.payment_confirmed' : 'admin.payment_confirm_repeated', null, [
            'pago_id' => $pago->id, 'transaccion_id' => $pago->transaccion_id, 'nota' => $data['nota'] ?? null,
            'vencido_forzado' => $vencido && $forzar, 'monto_ars' => $pago->monto_ars === null ? null : (float) $pago->monto_ars,
        ]);

        return response()->json(['success' => true, 'pago_id' => $pago->id, 'activado' => $activado]);
    }

    /**
     * Anula un pago pendiente sin cobrar. No borra filas: el pago pasa a 'anulado' (terminal, ver ActivadorPagos)
     * y, si su suscripción seguía 'pendiente', pasa a 'cancelada'. Si después llega un pago aprobado, no activa nada.
     */
    public function anular(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['motivo' => 'required|string|min:3|max:200']);
        $motivo = trim($data['motivo']);
        if ($motivo === '') {
            return response()->json(['error' => 'Indicá el motivo de la anulación.'], 422);
        }

        $resultado = DB::transaction(function () use ($id): array {
            $pago = Pago::whereKey($id)->lockForUpdate()->first();
            if (! $pago) {
                return ['error' => 'Pago no encontrado.', 'status' => 404];
            }
            if ($pago->estado !== 'pendiente') {
                return ['error' => "Solo se anulan pagos pendientes. Este pago está «{$pago->estado}».", 'status' => 409];
            }
            $pago->update(['estado' => 'anulado']);

            $suscripcionCancelada = false;
            $s = $pago->suscripcion_id ? Suscripcion::whereKey($pago->suscripcion_id)->lockForUpdate()->first() : null;
            if ($s && $s->estado === 'pendiente') {
                $s->update(['estado' => 'cancelada']);
                $suscripcionCancelada = true;
            }

            return ['pago' => $pago, 'suscripcion_cancelada' => $suscripcionCancelada];
        });

        if (isset($resultado['error'])) {
            return response()->json(['error' => $resultado['error']], $resultado['status']);
        }

        $pago = $resultado['pago'];
        $this->auditar('admin.payment_voided', null, [
            'pago_id' => $pago->id, 'transaccion_id' => $pago->transaccion_id, 'motivo' => $motivo,
            'actor_id' => $this->actor()->id, 'suscripcion_id' => $pago->suscripcion_id,
            'suscripcion_cancelada' => $resultado['suscripcion_cancelada'],
            'monto' => (float) $pago->monto, 'monto_ars' => $pago->monto_ars === null ? null : (float) $pago->monto_ars,
        ]);

        return response()->json(['success' => true, 'pago_id' => $pago->id, 'suscripcion_cancelada' => $resultado['suscripcion_cancelada']]);
    }

    public function refund(Request $request, \App\Services\ActivadorPagos $activador): JsonResponse
    {
        $data = $request->validate([
            'pago_id' => 'required|integer|exists:pagos,id',
            'motivo' => 'required|string|min:5|max:500',
            'monto' => 'nullable|numeric|gt:0',
        ]);

        $pago = Pago::with('suscripcion')->findOrFail($data['pago_id']);
        if ($pago->estado !== 'completado') {
            return response()->json(['error' => 'Solo se pueden reembolsar pagos completados.'], 422);
        }
        $monto = (float) ($data['monto'] ?? $pago->monto);
        if ($monto > (float) $pago->monto) {
            return response()->json(['error' => 'El reembolso no puede superar el pago original.'], 422);
        }

        $total = abs($monto - (float) $pago->monto) < 0.005;
        $aud = DB::transaction(function () use ($pago, $data, $monto, $activador): ?AuditoriaReembolso {
            // Total o parcial, el reembolso da de baja la suscripción junto con el pago (ver ActivadorPagos::reembolsar).
            if (! $activador->reembolsar($pago)) {
                return null;
            }

            return AuditoriaReembolso::create([
                'pago_id' => $pago->id,
                'cliente_id' => $pago->suscripcion->cliente_id,
                'motivo_solicitud' => $data['motivo'],
                'monto_devuelto' => $monto,
                'estado_auditoria' => 'procesado',
            ]);
        });
        if (! $aud) {
            return response()->json(['error' => 'Solo se pueden reembolsar pagos completados.'], 422);
        }
        $this->auditar('admin.refund', null, ['pago_id' => $pago->id, 'monto' => $monto, 'total' => $total]);

        return response()->json([
            'success' => true,
            'auditoria_id' => $aud->id,
            'aviso' => 'Reembolso registrado en SQL Server. La devolución en la pasarela debe hacerse en su consola.',
        ], 201);
    }

    public function pdf(int $id): Response
    {
        $pago = Pago::with(['suscripcion.cliente', 'suscripcion.plan'])->findOrFail($id);

        // La tipografía del PDF (DejaVu Sans) no incluye caracteres chinos: en chino la factura sale en inglés.
        $idioma = Idioma::actual() === 'zh' ? 'en' : Idioma::actual();
        $html = Idioma::con($idioma, fn () => view('pdf.invoice', ['pago' => $pago])->render());

        return TicketAdminController::renderPdf($html, "factura-{$pago->id}.pdf");
    }
}
