<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Pago;
use App\Services\ActivadorPagos;
use App\Services\AuditLogService;
use App\Services\ConfiguracionMercadoPagoException;
use App\Services\MercadoPagoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Notificaciones de Mercado Pago.
 * 1) Verifica x-signature (HMAC-SHA256 del manifiesto id/request-id/ts con MP_WEBHOOK_SECRET) antes de todo lo demás.
 * 2) No confía en el cuerpo: consulta el pago a la API de MP con el SDK.
 * 3) Exige live_mode acorde a MP_MODO (false en prueba, true en productivas). En prueba también acepta
 *    live_mode=true si la cuenta vendedora es de prueba (users/me): así reporta MP los pagos de usuarios de prueba.
 * 4) Activa solo con status approved, external_reference conocido y monto exacto en ARS.
 * Cada notificación válida queda en la auditoría; el plan se activa una sola vez aunque MP reintente.
 * Excepciones a la firma: merchant_order responde 200 sin hacer nada; el IPN viejo de pago (?topic=payment&id=X)
 * no trae firma, así que de él solo se toma el id y todo lo demás sale de la API de MP (pasos 2 a 4).
 */
final class MercadoPagoWebhookController extends Controller
{
    private const MEDIOS = [
        'credit_card' => 'tarjeta', 'debit_card' => 'tarjeta', 'prepaid_card' => 'tarjeta',
        'account_money' => 'saldo', 'bank_transfer' => 'transferencia', 'ticket' => 'efectivo', 'atm' => 'efectivo',
    ];

    public function handle(Request $request, ActivadorPagos $activador, AuditLogService $auditoria): JsonResponse
    {
        $topic = (string) ($request->query('topic') ?? '');
        $tipo = (string) ($request->input('type') ?? $request->query('type') ?? $topic);

        // Avisos de orden (merchant_order): no se usan para nada. Se responde 200 para que MP no reintente,
        // sin consultar a MP, sin tocar la base y sin auditoría: un aviso falso de este tipo no puede activar nada.
        if ($tipo === 'merchant_order') {
            return response()->json(['status' => 'ignorado']);
        }

        // Aviso IPN viejo (?topic=payment&id=X), que MP manda sin firma. Del aviso solo se usa el id:
        // el pago se consulta a la API de MP y se valida igual que el flujo firmado (modo, referencia, estado y monto).
        $ipnId = (string) ($request->query('id') ?? '');
        $esIpnPago = $topic === 'payment' && ctype_digit($ipnId)
            && $request->input('data.id') === null && $request->query('data_id') === null;

        if ($esIpnPago) {
            $dataId = $ipnId;
            $tipo = 'payment';
            $origen = 'ipn';
        } else {
            // Como pide MP: el id sale primero de data.id de la URL (PHP lo recibe como data_id) y, si no está, del cuerpo.
            $idUrl = (string) ($request->query('data_id') ?? '');
            $dataId = $idUrl !== '' ? $idUrl : (string) ($request->input('data.id') ?? '');
            $idDesde = $idUrl !== '' ? 'url' : ($dataId !== '' ? 'cuerpo' : 'ninguno');
            if (! $this->firmaValida($request, $dataId)) {
                Log::warning('MP: notificación con firma inválida', ['ip' => $request->ip(), ...$this->diagnosticoFirma($request, $dataId, $idDesde)]);

                return response()->json(['error' => 'Firma inválida.'], 401);
            }
            $origen = 'firmado';
        }

        $registrar = fn (string $resultado, array $extra = []) => $auditoria->record(
            'mercadopago.notificacion', 'webhook', $dataId, null, ['tipo' => $tipo, 'origen' => $origen, 'resultado' => $resultado, ...$extra],
        );

        if ($tipo !== 'payment' || ! ctype_digit($dataId)) {
            $registrar('ignorado');

            return response()->json(['status' => 'ignorado']);
        }

        try {
            $servicio = app(MercadoPagoService::class);
            $mp = $servicio->obtenerPago($dataId);
        } catch (ConfiguracionMercadoPagoException $e) {
            Log::error('MP: configuración de cobro inválida al procesar una notificación', ['motivo' => $e->getMessage()]);

            return response()->json(['error' => 'Configuración de cobro inválida.'], 500);
        } catch (\Throwable $e) {
            Log::warning('MP: no se pudo consultar el pago', ['mp' => $dataId, 'error' => $e->getMessage()]);

            return response()->json(['error' => 'No se pudo consultar el pago.'], 502); // MP reintenta
        }

        if ($mp === null) {
            $registrar('pago_inexistente');

            return response()->json(['status' => 'sin cambios']);
        }

        // Un pago de otro entorno (real en prueba, de prueba en productivas) nunca activa nada.
        // Excepción: los usuarios de prueba de MP pagan con live_mode=true; en prueba se aceptan solo si la cuenta vendedora es de prueba.
        $modo = config('services.mercadopago.modo');
        $esperadoLive = $modo === 'productivas';
        $liveAceptado = $mp['live_mode'] === $esperadoLive
            || ($modo === 'prueba' && $mp['live_mode'] === true && $servicio->cuentaVendedoraEsDePrueba());
        if (! $liveAceptado) {
            Log::warning('MP: live_mode no coincide con MP_MODO', ['mp' => $dataId, 'modo' => config('services.mercadopago.modo'), 'live_mode' => $mp['live_mode']]);
            $registrar('live_mode_no_coincide', ['live_mode' => $mp['live_mode']]);

            return response()->json(['status' => 'live_mode no coincide'], 422);
        }

        $pago = Pago::where('transaccion_id', (string) $mp['external_reference'])->where('pasarela_pago', 'mercadopago')->first();
        if (! $pago) {
            $registrar('pedido_desconocido', ['estado_mp' => $mp['status']]);

            return response()->json(['status' => 'sin cambios']);
        }
        if ($mp['status'] !== 'approved') {
            $registrar('sin_aprobar', ['pago' => $pago->id, 'estado_mp' => $mp['status']]);

            return response()->json(['status' => 'sin cambios']);
        }

        // El monto en pesos que se fijó al crear la preferencia; los pedidos anteriores a esa columna se recalculan con la tasa.
        $esperado = $pago->monto_ars !== null ? (float) $pago->monto_ars : (float) \App\Support\Cobro::montoArs((float) $pago->monto);
        if ($mp['currency_id'] !== 'ARS' || ! \App\Support\Cobro::mismoMonto((float) $mp['transaction_amount'], $esperado)) {
            Log::warning('MP: monto o moneda no coinciden', ['pago' => $pago->id, 'mp' => $dataId, 'esperado' => $esperado, 'recibido' => $mp['transaction_amount']]);
            $registrar('monto_no_coincide', ['pago' => $pago->id, 'esperado' => $esperado, 'recibido' => $mp['transaction_amount']]);

            return response()->json(['status' => 'monto no coincide'], 422);
        }

        $activado = $activador->completar($pago, self::MEDIOS[$mp['payment_type_id']] ?? 'no_definido');
        $registrar($activado ? 'activado' : 'repetido', ['pago' => $pago->id]);

        return response()->json(['status' => 'ok']);
    }

    private function firmaValida(Request $request, string $dataId): bool
    {
        $secret = (string) config('services.mercadopago.webhook_secret');
        if ($secret === '' || $dataId === '') {
            return false;
        }
        [$ts, $v1] = $this->leerFirma($request);
        if ($v1 === '') {
            return false;
        }

        return $this->coincide($this->manifiesto($dataId, (string) $request->header('x-request-id', ''), $ts), $v1, $secret);
    }

    /** ts y v1 del encabezado x-signature ("ts=...,v1=..."); vacíos si faltan. */
    private function leerFirma(Request $request): array
    {
        $partes = [];
        foreach (explode(',', (string) $request->header('x-signature')) as $kv) {
            [$k, $v] = array_pad(explode('=', trim($kv), 2), 2, '');
            $partes[$k] = $v;
        }

        return [(string) ($partes['ts'] ?? ''), (string) ($partes['v1'] ?? '')];
    }

    /** Texto firmado según MP: id, request-id y ts, cada parte solo si tiene valor. */
    private function manifiesto(string $dataId, string $requestId, string $ts): string
    {
        $id = ctype_alnum($dataId) ? strtolower($dataId) : $dataId;

        return ($id !== '' ? "id:{$id};" : '')
            .($requestId !== '' ? "request-id:{$requestId};" : '')
            .($ts !== '' ? "ts:{$ts};" : '');
    }

    private function coincide(string $manifiesto, string $v1, string $secret): bool
    {
        return hash_equals(hash_hmac('sha256', $manifiesto, $secret), $v1);
    }

    /**
     * TEMPORAL, para diagnosticar firmas rechazadas: solo dice qué llegó y de dónde salió el id.
     * Nunca registra la clave, la firma ni el request-id.
     */
    private function diagnosticoFirma(Request $request, string $dataId, string $idDesde): array
    {
        [$ts, $v1] = $this->leerFirma($request);
        $requestId = (string) $request->header('x-request-id', '');
        $secret = (string) config('services.mercadopago.webhook_secret');
        $sinRequestId = null; // null: no aplica (no llegó request-id, o falta id, v1 o clave)
        if ($requestId !== '' && $v1 !== '' && $dataId !== '' && $secret !== '') {
            $sinRequestId = $this->coincide($this->manifiesto($dataId, '', $ts), $v1, $secret);
        }

        return [
            'ts' => $ts !== '',
            'v1' => $v1 !== '',
            'x_request_id' => $requestId !== '',
            'id_desde' => $idDesde,
            'coincidiria_sin_request_id' => $sinRequestId,
        ];
    }
}
