<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\ConsultaMineai;
use App\Models\PermisosServidor;
use App\Services\AccesoServidor;
use App\Services\AuditLogService;
use App\Services\CreditosMineAi;
use App\Services\MineAiCliente;
use App\Services\NodeClient;
use App\Support\Cobro;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Mine AI para clientes. Orden: autorizar el servidor, descontar 1 crédito al DUEÑO del servidor (CreditosMineAi; un invitado
 * consume el cupo del dueño), pedir el log al demonio y consultar al servicio Python. Si algo falla después del descuento, el
 * crédito se devuelve. El staff no gasta créditos. Con la cuenta del dueño en Zona de Hielo no se consulta.
 */
final class MineAiController extends Controller
{
    private const STAFF = ['ceo', 'admin', 'soporte'];

    public function __construct(
        private CreditosMineAi $creditos,
        private MineAiCliente $ia,
        private NodeClient $node,
        private AccesoServidor $accesos,
    ) {}

    /**
     * Saldo propio, o el del dueño si se pide para un servidor compartido (serverId) en el que la cuenta es invitada:
     * el invitado consume el cupo del dueño y no puede comprarle paquetes.
     */
    public function saldo(Request $request): JsonResponse
    {
        /** @var Cliente $user */
        $user = $request->user();
        $serverId = $request->validate(['serverId' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/']])['serverId'] ?? null;
        $dueno = $serverId !== null && $this->accesos->acceso($user, $serverId) ? $this->duenoDe($serverId) : null;

        return response()->json([
            'success' => true,
            'pagador' => $dueno ? 'dueno' : 'propio',
            'saldo' => $this->creditos->saldo($dueno ?? $user),
            'paquetes' => self::paquetes(),
            'personalizado' => self::personalizado(),
            'compra_habilitada' => ! $dueno && (CheckoutController::pasarelasActivas()['mercadopago'] ?? false),
        ]);
    }

    private function duenoDe(string $serverId): ?Cliente
    {
        $uid = $this->accesos->duenoUid($serverId);

        return $uid === null ? null : Cliente::where('firebase_uid', $uid)->first();
    }

    /** @return list<array{consultas: int, precio_usd: float}> */
    public static function paquetes(): array
    {
        $out = [];
        foreach ((array) config('creditos.paquetes') as $consultas => $precio) {
            if ((int) $consultas > 0 && (float) $precio > 0) {
                // precio_ars: lo mismo que cobra Mercado Pago (Cobro::montoArs); null sin tasa.
                $out[] = ['consultas' => (int) $consultas, 'precio_usd' => round((float) $precio, 2), 'precio_ars' => Cobro::montoArs(round((float) $precio, 2))];
            }
        }

        return $out;
    }

    /**
     * Reglas de la cantidad personalizada (config/creditos.php): mínimo, máximo, múltiplo y tramos de precio, que son los
     * paquetes (desde N créditos, cada uno cuesta precio/N). Null si no está configurada o no hay paquetes.
     *
     * @return array{minimo: int, maximo: int, multiplo: int, tramos: list<array{desde: int, precio_usd: float}>}|null
     */
    public static function personalizado(): ?array
    {
        $c = config('creditos.personalizado');
        $tramos = array_map(fn (array $p) => ['desde' => $p['consultas'], 'precio_usd' => $p['precio_usd']], self::paquetes());
        if (! is_array($c) || $tramos === []) {
            return null;
        }
        usort($tramos, fn ($a, $b) => $a['desde'] <=> $b['desde']);
        $multiplo = max(1, (int) ($c['multiplo'] ?? 1));
        $minimo = max((int) ($c['minimo'] ?? 0), $tramos[0]['desde'], $multiplo);
        $maximo = (int) ($c['maximo'] ?? 0);

        return $maximo >= $minimo ? ['minimo' => $minimo, 'maximo' => $maximo, 'multiplo' => $multiplo, 'tramos' => $tramos] : null;
    }

    /** Precio en USD de una cantidad de créditos: un paquete, o una cantidad personalizada válida. Null si no se vende. */
    public static function precioCreditos(int $consultas): ?float
    {
        foreach (self::paquetes() as $p) {
            if ($p['consultas'] === $consultas) {
                return $p['precio_usd'];
            }
        }
        $c = self::personalizado();
        if ($c === null || $consultas < $c['minimo'] || $consultas > $c['maximo'] || $consultas % $c['multiplo'] !== 0) {
            return null;
        }
        $tramo = null;
        foreach ($c['tramos'] as $t) {
            if ($t['desde'] <= $consultas) {
                $tramo = $t;
            }
        }

        return round($consultas * $tramo['precio_usd'] / $tramo['desde'], 2);
    }

    /**
     * Lo que se va a mandar a Mine AI, para que el administrador lo revise antes de confirmar: el demonio lee el log y
     * reemplaza IP y nombres de jugadores por marcadores. No gasta créditos ni llama a Mine AI.
     */
    public function vistaPrevia(Request $request): JsonResponse
    {
        /** @var Cliente $user */
        $user = $request->user();
        $data = $request->validate(['serverId' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/']]);
        if ($bloqueo = $this->autorizar($request, $user, $data['serverId'])) {
            return $bloqueo;
        }
        $staff = in_array($user->role, self::STAFF, true);
        $pagador = $staff ? $user : $this->duenoDe($data['serverId']);
        if (! $staff && $pagador && $this->creditos->enZonaDeHielo($pagador)) {
            return response()->json(['success' => false, 'codigo' => 'cuenta_congelada', 'error' => 'La cuenta dueña de este servidor está en Zona de Hielo: Mine AI no está disponible.'], 403);
        }
        $r = $this->node->post('/api/admin/server-log', ['serverId' => $data['serverId']], 30);
        if (! $r['ok']) {
            return response()->json(['success' => false, 'error' => $r['data']['message'] ?? 'No se pudo leer el registro del servidor.'], $r['status'] === 404 ? 404 : 502);
        }

        return response()->json([
            'success' => true,
            'log' => (string) ($r['data']['log'] ?? ''),
            'vista' => (string) ($r['data']['vista'] ?? ''),
            'reemplazos' => $r['data']['reemplazos'] ?? ['jugadores' => 0, 'ips' => 0],
        ]);
    }

    public function consultar(Request $request, AuditLogService $audit): JsonResponse
    {
        /** @var Cliente $user */
        $user = $request->user();
        $data = $request->validate([
            'serverId' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/'],
            'lang' => ['sometimes', 'nullable', Rule::in(['es', 'en', 'zh'])],
            'pregunta' => ['sometimes', 'nullable', 'string', 'max:500'],
            // La vista previa que el administrador revisó y confirmó: se manda exactamente ese texto.
            'vista' => ['required', 'uuid'],
        ], ['vista.required' => 'Revisá lo que se va a enviar a Mine AI antes de confirmar.']);
        $serverId = $data['serverId'];
        if ($bloqueo = $this->autorizar($request, $user, $serverId)) {
            return $bloqueo;
        }

        // Paga el dueño del servidor (también cuando consulta un invitado). El staff no gasta créditos.
        $staff = in_array($user->role, self::STAFF, true);
        $pagador = $staff ? $user : $this->duenoDe($serverId);
        if (! $pagador) {
            return response()->json(['success' => false, 'error' => 'No encontramos la cuenta dueña de este servidor.'], 404);
        }
        $esDueno = $pagador->id === $user->id;
        if (! $staff && $this->creditos->enZonaDeHielo($pagador)) {
            return response()->json(['success' => false, 'codigo' => 'cuenta_congelada', 'error' => 'La cuenta dueña de este servidor está en Zona de Hielo: Mine AI no está disponible.'], 403);
        }
        $reserva = $staff ? ['origen' => 'staff', 'lote' => null] : $this->creditos->reservar($pagador);
        if ($reserva === null) {
            return response()->json([
                'success' => false,
                'codigo' => 'sin_creditos',
                'error' => $esDueno
                    ? 'Te quedaste sin consultas de Mine AI. Comprá un paquete para seguir usándola.'
                    : 'El dueño del servidor se quedó sin consultas de Mine AI. Solo el dueño puede comprar más.',
                'pagador' => $esDueno ? 'propio' : 'dueno',
                'saldo' => $this->creditos->saldo($pagador),
                'paquetes' => $esDueno ? self::paquetes() : [],
            ], 402);
        }
        $origen = $reserva['origen'];
        $devolver = fn () => $staff ? null : $this->creditos->devolver($pagador, $reserva);
        $saldo = fn () => $this->creditos->saldo($pagador);

        $r = $this->node->post('/api/admin/server-log', ['serverId' => $serverId, 'vista' => $data['vista']], 30);
        if (! $r['ok']) {
            $devolver();
            if ($r['status'] === 410) {
                return response()->json(['success' => false, 'codigo' => 'vista_vencida', 'error' => 'La vista previa venció. Volvé a revisar el registro antes de enviarlo.', 'saldo' => $saldo()], 410);
            }

            return response()->json(['success' => false, 'error' => $r['data']['message'] ?? 'No se pudo leer el registro del servidor.'], $r['status'] === 404 ? 404 : 502);
        }
        $log = (string) ($r['data']['log'] ?? '');
        if (trim($log) === '') {
            $devolver();

            return response()->json(['success' => true, 'analysis' => ['mensaje' => 'El servidor todavía no generó registros. Encendelo y volvé a analizar.', 'paso_a_paso' => []], 'saldo' => $saldo()]);
        }

        $res = $this->ia->consultar($log, $data['lang'] ?? 'es', $data['pregunta'] ?? null);
        ConsultaMineai::create([
            'cliente_id' => $pagador->id,
            'solicitante_id' => $user->id,
            'servidor_id' => $serverId,
            'origen' => $origen,
            'estado' => $res['ok'] ? 'completada' : 'fallida',
            'proveedor' => $res['proveedor'] ?? null,
            'modelo' => $res['modelo'] ?? null,
            'tokens_entrada' => $res['tokens_entrada'] ?? null,
            'tokens_salida' => $res['tokens_salida'] ?? null,
        ]);
        if (! $res['ok']) {
            $devolver();

            return response()->json([
                'success' => false,
                'codigo' => 'mineai_no_disponible',
                'error' => 'Mine AI no está disponible en este momento. No se descontó ninguna consulta; probá de nuevo en unos minutos.',
                'saldo' => $saldo(),
            ], 503);
        }

        $analysis = MineAiCliente::analisis($res['respuesta']);
        try {
            $audit->record('mine-ai.diagnosis.completed', 'cliente', (string) $user->id, $serverId, [
                'origen' => $origen,
                'pagador_id' => $pagador->id,
                'hay_que_borrar' => (bool) ($analysis['hay_que_borrar'] ?? false),
                'archivo_a_borrar' => $analysis['archivo_a_borrar'] ?? null,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['success' => true, 'analysis' => $analysis, 'pagador' => $esDueno ? 'propio' : 'dueno', 'saldo' => $saldo()]);
    }

    /** Dueño, invitado con el permiso "registro" o ceo/admin. Un servidor que el demonio no conoce no se analiza. */
    private function autorizar(Request $request, Cliente $user, string $serverId): ?JsonResponse
    {
        if (in_array($user->role, ['ceo', 'admin'], true)) {
            return null;
        }
        $acceso = $this->accesos->acceso($user, $serverId);
        if ($acceso) {
            $exigidos = PermisosServidor::requeridos('POST', 'api/server/mine-ai', $request->input());

            return $exigidos !== null && PermisosServidor::alcanza($exigidos, $acceso->permisosEfectivos())
                ? null
                : response()->json(['success' => false, 'error' => 'No tenés permiso para hacer esto en este servidor.'], 403);
        }
        if ($this->accesos->duenoUid($serverId) === null) {
            return response()->json(['success' => false, 'error' => 'El servidor no existe o el panel no responde.'], 404);
        }

        return $this->accesos->esDueno($user, $serverId)
            ? null
            : response()->json(['success' => false, 'error' => 'No tenés permisos sobre este servidor.'], 403);
    }
}
