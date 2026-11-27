<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Pago;
use App\Services\ActivadorPagos;
use App\Services\AuditLogService;
use App\Services\UalaService;
use App\Support\Cobro;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Aviso de Ualá Bis (https://developers.ualabis.com.ar/v2/orders/create/webhook): {uuid, external_reference, status, ...}.
 * La documentación no describe ninguna firma, así que el cuerpo no se usa para decidir: se reconsulta la orden a Ualá
 * (GET /orders/{uuid}) y solo una orden APPROVED, de este pedido y por el monto exacto, activa algo vía ActivadorPagos.
 * Responder 200 confirma la recepción; cualquier otro código hace que Ualá reintente (hasta 3 veces más).
 */
final class UalaWebhookController extends Controller
{
    public function handle(Request $request, ActivadorPagos $activador, AuditLogService $auditoria): JsonResponse
    {
        $uuid = (string) $request->input('uuid', '');
        $registrar = fn (string $resultado, array $extra = []) => rescue(fn () => $auditoria->record(
            'uala.notificacion', 'webhook', $uuid, null, ['resultado' => $resultado, ...$extra],
        ), report: true);

        if (! preg_match('/^[A-Za-z0-9-]{8,64}$/', $uuid)) {
            return response()->json(['status' => 'ignorado'], 400);
        }
        if (! UalaService::configurado()) {
            $registrar('deshabilitado');

            return response()->json(['status' => 'ignorado']);
        }

        $pago = Pago::where('pasarela_pago', 'uala')->where('referencia_pasarela', $uuid)->first();
        if (! $pago) {
            $registrar('pedido_desconocido');

            return response()->json(['status' => 'sin cambios']);
        }

        try {
            $orden = app(UalaService::class)->obtenerOrden($uuid);
        } catch (\Throwable $e) {
            Log::warning('Ualá: no se pudo consultar la orden', ['pago' => $pago->id, 'error' => $e->getMessage()]);

            return response()->json(['error' => 'No se pudo consultar la orden.'], 502); // Ualá reintenta
        }

        if ($orden === null || $orden['status'] !== 'APPROVED') {
            $registrar('sin_aprobar', ['pago' => $pago->id, 'estado_uala' => $orden['status'] ?? null]);

            return response()->json(['status' => 'sin cambios']);
        }
        if ($orden['external_reference'] !== $pago->transaccion_id || ! Cobro::mismoMonto($orden['amount'], (float) $pago->monto_ars)) {
            Log::warning('Ualá: la orden no coincide con el pedido', ['pago' => $pago->id, 'esperado' => (float) $pago->monto_ars, 'recibido' => $orden['amount']]);
            $registrar('no_coincide', ['pago' => $pago->id]);

            return response()->json(['status' => 'no coincide'], 422);
        }

        $activado = $activador->completar($pago, 'no_definido');
        $registrar($activado ? 'activado' : 'repetido', ['pago' => $pago->id]);

        return response()->json(['status' => 'ok']);
    }
}
