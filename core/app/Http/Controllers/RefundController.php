<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditoriaReembolso;
use App\Models\Cliente;
use App\Models\Pago;
use App\Services\ActivadorPagos;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class RefundController extends Controller
{
    public function solicitarReembolso(Request $request, int $pagoId, ActivadorPagos $activador): JsonResponse
    {
        $data = $request->validate([
            'motivo_solicitud' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $firebaseUid = (string) $request->attributes->get('firebase_uid');
        $cliente = Cliente::where('firebase_uid', $firebaseUid)->firstOrFail();
        $pago = Pago::with('suscripcion')
            ->whereKey($pagoId)
            ->whereHas('suscripcion', fn ($query) => $query->where('cliente_id', $cliente->id))
            ->firstOrFail();

        if ($pago->estado !== 'completado') {
            return response()->json(['error' => 'Solo se pueden reembolsar pagos completados.'], 422);
        }

        $fechaPago = CarbonImmutable::parse($pago->fecha_transaccion ?? $pago->created_at);
        if (CarbonImmutable::now()->greaterThan($fechaPago->addDays(30))) {
            AuditoriaReembolso::create([
                'pago_id' => $pago->id,
                'cliente_id' => $cliente->id,
                'motivo_solicitud' => $data['motivo_solicitud'],
                'monto_devuelto' => $pago->monto,
                'estado_auditoria' => 'rechazado',
            ]);

            return response()->json(['error' => 'El plazo de reembolso de 30 días ha expirado.'], 422);
        }

        $auditoria = DB::transaction(function () use ($pago, $cliente, $data, $activador): ?AuditoriaReembolso {
            // Pago + suscripción en la misma transacción: el plan deja de estar vigente junto con el reembolso.
            if (! $activador->reembolsar($pago)) {
                return null;
            }

            return AuditoriaReembolso::create([
                'pago_id' => $pago->id,
                'cliente_id' => $cliente->id,
                'motivo_solicitud' => $data['motivo_solicitud'],
                'monto_devuelto' => $pago->monto,
                'estado_auditoria' => 'solicitado',
            ]);
        });
        if (! $auditoria) {
            return response()->json(['error' => 'Solo se pueden reembolsar pagos completados.'], 422);
        }

        // Los servidores no se borran: reembolsar() los congela al confirmar la transacción (igual que el Panel Admin).
        // Si el demonio no respondió, quedan pendientes de congelar y suscripciones:vencer reintenta.
        $auditoria->update(['estado_auditoria' => 'procesado']);
        $pendiente = $pago->suscripcion()->whereNotNull('congelar_pendiente_desde')->exists();

        return response()->json([
            'success' => true,
            'message' => $pendiente
                ? 'Reembolso aprobado. Tus servidores se van a detener en breve.'
                : 'Reembolso aprobado y servidores detenidos.',
            'auditoria_id' => $auditoria->id,
            'congelado_pendiente' => $pendiente,
        ], 202);
    }

    public function historial(Request $request): JsonResponse
    {
        $cliente = Cliente::where('firebase_uid', (string) $request->attributes->get('firebase_uid'))->first();
        abort_unless($cliente && $cliente->role === 'ceo', 403);

        return response()->json(AuditoriaReembolso::with(['pago', 'cliente'])
            ->latest()
            ->paginate(50));
    }
}
