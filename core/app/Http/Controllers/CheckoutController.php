<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Api\MineAiController;
use App\Models\Pago;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\TicketSoporte;
use App\Services\ConfiguracionMercadoPagoException;
use App\Services\MercadoPagoService;
use App\Services\NodeClient;
use App\Services\UalaService;
use App\Support\Catalogo;
use App\Support\Cobro;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Inicia un pago: valida plan y ciclo, calcula el monto en servidor y redirige a la pasarela.
 * La suscripción queda "pendiente" hasta que un webhook verificado (o el Panel Admin) confirme el pago.
 */
class CheckoutController extends Controller
{
    /** Descuentos por ciclo: los mismos que muestran planes.html y checkout.html. */
    public const DESCUENTOS = [1 => 0, 3 => 10, 6 => 15, 12 => 20];

    /**
     * Estado de cada medio, según su flag y su configuración real (siempre con PAGOS_ACTIVOS=true y la tasa cargada):
     * - activo:       se puede pagar.
     * - proximamente: flag apagado (o sin pasarela disponible); se muestra deshabilitado.
     * - oculto:       flag encendido pero faltan datos (alias/CBU, credenciales): no se muestra.
     * mercadopago / tarjeta: Checkout Pro (las tarjetas van dentro de la misma preferencia); sin flag propio.
     * transferencia_mp: la misma preferencia de Checkout Pro (saldo de MP o transferencia a la cuenta de MP del
     *   comprador), con flag MP_TRANSFERENCIA_HABILITADA. No excluye ningún medio de pago.
     */
    public static function estadosPasarelas(): array
    {
        $base = (bool) config('services.pagos_activos') && Cobro::tasa() !== null;
        $mp = filled(config('services.mercadopago.access_token')) && filled(config('services.mercadopago.webhook_secret'));
        $t = config('services.transferencia');
        $estado = fn (bool $flag, bool $listo): string => ! $flag ? 'proximamente' : (! $listo ? 'oculto' : ($base ? 'activo' : 'proximamente'));

        return [
            'mercadopago' => $base && $mp ? 'activo' : 'proximamente',
            'tarjeta' => $base && $mp ? 'activo' : 'proximamente',
            'transferencia_mp' => $estado((bool) config('services.mercadopago.transferencia_habilitada'), $mp),
            'uala' => $estado((bool) config('services.uala.habilitado'), UalaService::configurado()),
            'transferencia' => $estado(
                (bool) ($t['habilitada'] ?? false),
                filled($t['alias'] ?? null) && filled($t['cbu'] ?? null) && filled($t['titular'] ?? null),
            ),
        ];
    }

    /** true = se puede pagar con ese medio. */
    public static function pasarelasActivas(): array
    {
        return array_map(fn (string $e) => $e === 'activo', self::estadosPasarelas());
    }

    public function pasarelas(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'pasarelas' => self::pasarelasActivas(),
            'estados' => self::estadosPasarelas(),
            'tasa_ars' => Cobro::tasa(),
            'descuentos' => self::DESCUENTOS,
            'asistidos' => self::ASISTIDOS,
        ]);
    }

    /** Plan que se puede comprar (publicado en config/planes.php y con su fila en la tabla planes), o el error a devolver. */
    private static function planComprable(string $nombre): Plan|JsonResponse
    {
        $nombre = strtolower($nombre);
        if ((Catalogo::plan($nombre)['estado'] ?? null) === 'solo_cotizar') {
            return response()->json(['success' => false, 'error' => 'Este plan se cotiza a medida. Pedí un presupuesto desde la página de planes.', 'solo_cotizar' => true], 422);
        }
        $plan = Catalogo::comprable($nombre) ? Plan::where('nombre', $nombre)->first() : null;

        return $plan ?? response()->json(['success' => false, 'error' => 'Ese plan no está disponible.'], 422);
    }

    /** Segundos que se espera a Node antes de cobrar: si no contesta a tiempo, el cobro sigue igual. */
    private const ESPERA_CAPACIDAD_S = 3;

    /**
     * Antes de crear el cobro se le pregunta a Node si entra un servidor del plan (GET /api/capacidad): si no entra, 409
     * sin_capacidad y no se crea nada. Si Node no responde o contesta otra cosa, se deja pasar: no se frenan ventas por una
     * caída, y si después no hay lugar sigue el aviso al equipo (NodeProxyController::siNoHayLugar).
     */
    private function sinLugar($cliente, Plan $plan): ?JsonResponse
    {
        $r = app(NodeClient::class)->get('/api/capacidad', array_filter([
            'memoria_mb' => (int) $plan->memoria_mb,
            'cpu_cores' => (int) $plan->cpu_cores,
            'uid' => (string) ($cliente->firebase_uid ?? ''),
        ], fn ($v) => $v !== ''), self::ESPERA_CAPACIDAD_S);
        if (! $r['ok'] || ($r['data']['entra'] ?? null) !== false) {
            return null;
        }
        Log::info('Checkout: sin lugar para el plan, no se crea el cobro', ['cliente' => $cliente->id, 'plan' => $plan->nombre]);

        return response()->json([
            'success' => false,
            'codigo' => 'sin_capacidad',
            'error' => 'En este momento no tenemos lugar para el plan '.(Catalogo::plan($plan->nombre)['titulo'] ?? ucfirst($plan->nombre)).'. No se te cobró nada: probá más tarde o escribinos desde Soporte.',
        ], 409);
    }

    private static function clienteId(Request $request): ?int
    {
        $id = $request->user()?->id;

        return $id === null ? null : (int) $id;
    }

    /** Precios especiales de la cuenta logueada (config/precios_cuenta.php); vacío para el resto. */
    public function preciosCuenta(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'precios' => (object) Cobro::preciosCuenta(self::clienteId($request))]);
    }

    /** Total del plan y ciclo en USD y en ARS, calculado acá con la misma función que usa el cobro. */
    public function cotizacion(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_nombre' => ['required', 'string', 'max:40'],
            'ciclo_meses' => ['required', 'integer', Rule::in(array_keys(self::DESCUENTOS))],
        ]);
        $plan = self::planComprable($data['plan_nombre']);
        if ($plan instanceof JsonResponse) {
            return $plan;
        }
        $usd = Cobro::montoUsd($plan, (int) $data['ciclo_meses'], self::clienteId($request));

        return response()->json([
            'success' => true,
            'plan' => $plan->nombre,
            'ciclo_meses' => (int) $data['ciclo_meses'],
            'monto_usd' => $usd,
            'monto_ars' => Cobro::montoArs($usd),
            'tasa_ars' => Cobro::tasa(),
        ]);
    }

    public function crearPago(Request $request, string $pasarela): JsonResponse
    {
        $data = $request->validate([
            'plan_nombre' => ['required', 'string', 'max:40'],
            'ciclo_meses' => ['required', 'integer', Rule::in(array_keys(self::DESCUENTOS))],
            'monto_ars' => ['required', 'numeric', 'gt:0', 'max:999999999'], // el total en pesos que vio el cliente
        ]);

        $pasarela = strtolower($pasarela);
        $activas = self::pasarelasActivas();
        if (! array_key_exists($pasarela, $activas)) {
            return response()->json(['success' => false, 'error' => 'Pasarela no soportada.'], 422);
        }
        if (! $activas[$pasarela]) {
            return response()->json(['success' => false, 'error' => 'Este medio de pago todavía no está disponible.'], 503);
        }

        // Configuración incoherente de Mercado Pago (modo vs. token): se corta acá, antes de crear pedido alguno.
        $mp = null;
        if (in_array($pasarela, ['mercadopago', 'tarjeta', 'transferencia_mp'], true)) {
            try {
                $mp = app(MercadoPagoService::class);
            } catch (ConfiguracionMercadoPagoException $e) {
                Log::error('MP: configuración de cobro inválida', ['motivo' => $e->getMessage()]);

                return response()->json(['success' => false, 'error' => 'Error de configuración del cobro. Avisá a soporte.'], 500);
            }
        }

        $cliente = $request->user();
        $plan = self::planComprable($data['plan_nombre']);
        if ($plan instanceof JsonResponse) {
            return $plan;
        }

        $ciclo = (int) $data['ciclo_meses'];
        $monto = Cobro::montoUsd($plan, $ciclo, self::clienteId($request));
        $montoArs = (float) Cobro::montoArs($monto); // pasarelasActivas() ya exige la tasa
        // Lo que se cobra tiene que ser exactamente lo que el cliente vio: si cambió (tasa o precio), no se crea nada.
        if (! Cobro::mismoMonto($montoArs, (float) $data['monto_ars'])) {
            return response()->json([
                'success' => false,
                'error' => 'El monto en pesos cambió. Revisá el nuevo total y confirmá de nuevo.',
                'monto_ars' => $montoArs,
            ], 409);
        }

        if ($sinLugar = $this->sinLugar($cliente, $plan)) {
            return $sinLugar;
        }

        return match ($pasarela) {
            'transferencia' => $this->crearTransferencia($cliente, $plan, $ciclo, $monto, $montoArs),
            'uala' => $this->crearUala($cliente, $plan, $ciclo, $monto, $montoArs),
            default => $this->crearMercadoPago($mp, $cliente, $plan, $ciclo, $monto, $montoArs), // mercadopago, tarjeta y transferencia_mp
        };
    }

    /**
     * Compra de consultas de Mine AI (un paquete o una cantidad personalizada, config/creditos.php) con Checkout Pro de Mercado Pago.
     * El pago queda atado a la suscripción vigente (pagos -> suscripciones, 3FN) con concepto "creditos"; lo acredita
     * ActivadorPagos::completar al llegar el webhook verificado, una sola vez. Bloqueado mientras PAGOS_ACTIVOS=false.
     */
    public function comprarCreditos(Request $request): JsonResponse
    {
        $data = $request->validate([
            // Cantidad de créditos: un paquete o una cantidad personalizada (mínimo, máximo y múltiplo de config/creditos.php).
            'paquete' => ['required', 'integer', function (string $campo, mixed $valor, \Closure $falla) {
                if (MineAiController::precioCreditos((int) $valor) === null) {
                    $falla('Esa cantidad de consultas no se vende.');
                }
            }],
            'monto_ars' => ['required', 'numeric', 'gt:0', 'max:999999999'],
        ]);
        if (! (self::pasarelasActivas()['mercadopago'] ?? false)) {
            return response()->json(['success' => false, 'error' => 'La compra de consultas todavía no está disponible.'], 503);
        }
        try {
            $mp = app(MercadoPagoService::class);
        } catch (ConfiguracionMercadoPagoException $e) {
            Log::error('MP: configuración de cobro inválida', ['motivo' => $e->getMessage()]);

            return response()->json(['success' => false, 'error' => 'Error de configuración del cobro. Avisá a soporte.'], 500);
        }
        $cliente = $request->user();
        $suscripcion = Suscripcion::where('cliente_id', $cliente->id)->vigentes()->latest('id')->first();
        if (! $suscripcion) {
            return response()->json(['success' => false, 'codigo' => 'plan_requerido', 'error' => 'Necesitás un plan activo para comprar consultas.'], 402);
        }
        $consultas = (int) $data['paquete'];
        $monto = (float) MineAiController::precioCreditos($consultas);
        $montoArs = (float) Cobro::montoArs($monto);
        if (! Cobro::mismoMonto($montoArs, (float) $data['monto_ars'])) {
            return response()->json(['success' => false, 'error' => 'El monto en pesos cambió. Revisá el nuevo total y confirmá de nuevo.', 'monto_ars' => $montoArs], 409);
        }

        $transaccionId = 'CRE-'.Str::upper(Str::random(16));
        $pago = Pago::create([
            'suscripcion_id' => $suscripcion->id,
            'concepto' => 'creditos',
            'creditos' => $consultas,
            'monto' => $monto,
            'monto_ars' => $montoArs,
            'tasa_ars' => Cobro::tasa(),
            'pasarela_pago' => 'mercadopago',
            'medio_pago' => 'no_definido',
            'transaccion_id' => $transaccionId,
            'estado' => 'pendiente',
        ]);
        try {
            $redirect = $mp->crearPreferenciaCreditos($consultas, $monto, $transaccionId, $cliente->email);
        } catch (\Throwable $e) {
            Log::warning('MP: no se pudo crear la preferencia de créditos', ['pago' => $pago->id, 'error' => $e->getMessage()]);
            $pago->update(['estado' => 'fallido']);

            return response()->json(['success' => false, 'error' => 'La pasarela no respondió. Probá de nuevo en unos minutos.'], 502);
        }

        return response()->json(['success' => true, 'redirect_url' => $redirect, 'transaccion_id' => $transaccionId, 'monto_usd' => $monto, 'monto_ars' => $montoArs]);
    }

    /** Suscripción y pago "pendiente" en una transacción. */
    private function pedido($cliente, Plan $plan, int $ciclo, float $monto, array $pago): array
    {
        return DB::transaction(function () use ($cliente, $plan, $ciclo, $monto, $pago) {
            $suscripcion = Suscripcion::create(['cliente_id' => $cliente->id, 'plan_id' => $plan->id, 'ciclo_meses' => $ciclo, 'estado' => 'pendiente']);

            // Con monto en pesos se guarda la tasa con la que se calculó, para el comprobante.
            $tasa = isset($pago['monto_ars']) ? ['tasa_ars' => Cobro::tasa()] : [];

            return [$suscripcion, Pago::create($pago + $tasa + ['suscripcion_id' => $suscripcion->id, 'monto' => $monto, 'estado' => 'pendiente'])];
        });
    }

    private function crearMercadoPago(MercadoPagoService $mp, $cliente, Plan $plan, int $ciclo, float $monto, float $montoArs): JsonResponse
    {
        $transaccionId = 'PRO-'.Str::upper(Str::random(16));
        [$suscripcion, $pago] = $this->pedido($cliente, $plan, $ciclo, $monto, [
            'pasarela_pago' => 'mercadopago',
            'medio_pago' => 'no_definido', // lo completa el webhook con el medio real
            'transaccion_id' => $transaccionId,
            'monto_ars' => $montoArs,
        ]);

        try {
            $redirect = $mp->crearPreferencia($plan, $ciclo, $monto, $transaccionId, $cliente->email);
        } catch (\Throwable $e) {
            Log::warning('MP: no se pudo crear la preferencia', ['pago' => $pago->id, 'error' => $e->getMessage()]);
            $redirect = null;
        }

        if (! $redirect) {
            $pago->update(['estado' => 'fallido']);
            $suscripcion->update(['estado' => 'cancelada']);

            return response()->json(['success' => false, 'error' => 'La pasarela no respondió. Probá de nuevo en unos minutos.'], 502);
        }

        return response()->json([
            'success' => true,
            'redirect_url' => $redirect,
            'transaccion_id' => $transaccionId,
            'monto_usd' => $monto,
            'monto_ars' => $montoArs,
        ]);
    }

    /** Referencia corta y única para el concepto de la transferencia (sin caracteres ambiguos como 0/O o 1/I). */
    private static function referenciaTransferencia(): string
    {
        for ($i = 0; $i < 10; $i++) {
            $ref = 'TR-'.substr(str_shuffle(str_repeat('ABCDEFGHJKLMNPQRSTUVWXYZ23456789', 3)), 0, 6);
            if (! Pago::where('transaccion_id', $ref)->exists()) {
                return $ref;
            }
        }
        throw new \RuntimeException('No se pudo generar una referencia de transferencia única.');
    }

    private function crearTransferencia($cliente, Plan $plan, int $ciclo, float $monto, float $montoArs): JsonResponse
    {
        // Reintentar no duplica: mismo cliente, plan, ciclo y monto, todavía sin vencer → el mismo pedido.
        $pago = Pago::where('pasarela_pago', 'transferencia')->where('estado', 'pendiente')->where('vence_at', '>', now())
            ->where('monto_ars', $montoArs)
            ->whereHas('suscripcion', fn ($q) => $q->where('cliente_id', $cliente->id)->where('plan_id', $plan->id)->where('ciclo_meses', $ciclo)->where('estado', 'pendiente'))
            ->latest('id')->first();

        if (! $pago) {
            [, $pago] = $this->pedido($cliente, $plan, $ciclo, $monto, [
                'pasarela_pago' => 'transferencia',
                'medio_pago' => 'transferencia',
                'transaccion_id' => self::referenciaTransferencia(),
                'monto_ars' => $montoArs,
                'vence_at' => now()->addHours((int) config('services.transferencia.vence_horas')),
            ]);
        }

        return response()->json(['success' => true, 'transferencia' => self::datosTransferencia($pago)], 201);
    }

    /** Lo que ve el cliente: datos de la cuenta (de las variables de entorno), monto fijo, referencia y vencimiento. */
    private static function datosTransferencia(Pago $pago): array
    {
        return [
            'alias' => (string) config('services.transferencia.alias'),
            'cbu' => (string) config('services.transferencia.cbu'),
            'titular' => (string) config('services.transferencia.titular'),
            'referencia' => $pago->transaccion_id,
            'monto_ars' => (float) $pago->monto_ars,
            'monto_usd' => (float) $pago->monto,
            'vence_at' => $pago->vence_at?->toIso8601String(),
            'estado' => $pago->estado,
        ];
    }

    /** El cliente vuelve a ver su transferencia pendiente (solo la propia). */
    public function verTransferencia(Request $request, string $referencia): JsonResponse
    {
        $pago = Pago::where('pasarela_pago', 'transferencia')->where('transaccion_id', $referencia)
            ->whereHas('suscripcion', fn ($q) => $q->where('cliente_id', $request->user()->id))->first();
        if (! $pago) {
            return response()->json(['success' => false, 'error' => 'No encontramos esa transferencia.'], 404);
        }

        return response()->json(['success' => true, 'transferencia' => self::datosTransferencia($pago)]);
    }

    private function crearUala($cliente, Plan $plan, int $ciclo, float $monto, float $montoArs): JsonResponse
    {
        if ($montoArs < UalaService::MONTO_MIN || $montoArs > UalaService::MONTO_MAX) {
            return response()->json(['success' => false, 'error' => 'Ualá Bis no acepta este monto. Elegí otro medio de pago.'], 422);
        }
        $transaccionId = 'UAL-'.Str::upper(Str::random(16));
        [$suscripcion, $pago] = $this->pedido($cliente, $plan, $ciclo, $monto, [
            'pasarela_pago' => 'uala',
            'medio_pago' => 'no_definido',
            'transaccion_id' => $transaccionId,
            'monto_ars' => $montoArs,
        ]);

        $base = rtrim((string) config('app.url'), '/');
        $retorno = http_build_query(['plan' => $plan->nombre, 'ciclo' => $ciclo]);
        try {
            $orden = app(UalaService::class)->crearOrden(
                $montoArs,
                'ProServers Plan '.ucfirst($plan->nombre).' x '.$ciclo.' '.($ciclo === 1 ? 'mes' : 'meses'),
                $transaccionId,
                $base.'/pago/exito?'.$retorno,
                $base.'/checkout.html?'.$retorno.'&estado=error',
                $base.'/api/webhooks/uala',
            );
        } catch (\Throwable $e) {
            Log::warning('Ualá: no se pudo crear la orden', ['pago' => $pago->id, 'error' => $e->getMessage()]);
            $pago->update(['estado' => 'fallido']);
            $suscripcion->update(['estado' => 'cancelada']);

            return response()->json(['success' => false, 'error' => 'La pasarela no respondió. Probá de nuevo en unos minutos.'], 502);
        }
        $pago->update(['referencia_pasarela' => $orden['uuid']]);

        return response()->json([
            'success' => true,
            'redirect_url' => $orden['checkout_link'],
            'transaccion_id' => $transaccionId,
            'monto_usd' => $monto,
            'monto_ars' => $montoArs,
        ]);
    }

    /** Medios con cobro asistido: el staff envía el link (o los datos de transferencia) y confirma desde el Panel Admin. */
    public const ASISTIDOS = [
        'tarjeta' => 'Tarjeta de crédito o débito', 'mercadopago' => 'Mercado Pago',
        'uala' => 'Ualá Bis', 'transferencia' => 'Transferencia bancaria',
    ];

    /** Medio de pago (columna medio_pago) de cada pedido asistido; el staff lo corrige al confirmar si hace falta. */
    private const MEDIO_ASISTIDO = ['tarjeta' => 'tarjeta', 'transferencia' => 'transferencia'];

    /**
     * Pago asistido: deja la suscripción y el pago "pendiente" en SQL Server y abre un ticket con la referencia.
     * El Panel Admin lo confirma con /api/admin/accounting/confirm, que activa el plan igual que un webhook.
     */
    public function asistido(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_nombre' => ['required', 'string', 'max:40'],
            'ciclo_meses' => ['required', 'integer', Rule::in(array_keys(self::DESCUENTOS))],
            'medio' => ['required', Rule::in(array_keys(self::ASISTIDOS))],
        ]);
        $cliente = $request->user();
        $plan = self::planComprable($data['plan_nombre']);
        if ($plan instanceof JsonResponse) {
            return $plan;
        }
        if ($sinLugar = $this->sinLugar($cliente, $plan)) {
            return $sinLugar;
        }
        $ciclo = (int) $data['ciclo_meses'];
        $monto = Cobro::montoUsd($plan, $ciclo, self::clienteId($request));

        // Un pedido pendiente por cliente, plan, ciclo y medio: reintentar no duplica cobros.
        $pago = Pago::where('pasarela_pago', $data['medio'])->where('estado', 'pendiente')->where('transaccion_id', 'like', 'ASI-%')
            ->whereHas('suscripcion', fn ($q) => $q->where('cliente_id', $cliente->id)->where('plan_id', $plan->id)->where('ciclo_meses', $ciclo)->where('estado', 'pendiente'))
            ->where('created_at', '>=', now()->subDay())->first();

        if (! $pago) {
            $pago = DB::transaction(function () use ($cliente, $plan, $ciclo, $monto, $data) {
                $suscripcion = Suscripcion::create(['cliente_id' => $cliente->id, 'plan_id' => $plan->id, 'ciclo_meses' => $ciclo, 'estado' => 'pendiente']);
                $pago = Pago::create([
                    'suscripcion_id' => $suscripcion->id,
                    'monto' => $monto,
                    'pasarela_pago' => $data['medio'],
                    'medio_pago' => self::MEDIO_ASISTIDO[$data['medio']] ?? 'no_definido',
                    'estado' => 'pendiente',
                    'transaccion_id' => 'ASI-'.Str::upper(Str::random(12)),
                ]);
                $ticket = TicketSoporte::firstOrCreate(['cliente_id' => $cliente->id, 'estado' => 'abierto']);
                $ticket->mensajes()->create(['remitente' => 'user', 'mensaje' => sprintf(
                    'Pedido de pago %s · Plan %s · %d %s · USD %s · Medio: %s. Envíenme el link o los datos para pagar.',
                    $pago->transaccion_id, ucfirst($plan->nombre), $ciclo, $ciclo === 1 ? 'mes' : 'meses', number_format($monto, 2, '.', ''), self::ASISTIDOS[$data['medio']]
                )]);

                return $pago;
            });
        }

        return response()->json([
            'success' => true,
            'transaccion_id' => $pago->transaccion_id,
            'monto_usd' => (float) $pago->monto,
            'medio' => self::ASISTIDOS[$data['medio']],
        ], 201);
    }
}
