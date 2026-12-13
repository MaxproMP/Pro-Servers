<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\PermisosServidor;
use App\Models\Suscripcion;
use App\Services\AccesoServidor;
use App\Services\AvisoVentaDiscord;
use App\Services\NodeClient;
use App\Support\Catalogo;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Único camino del navegador hacia el demonio Node.
 * Laravel firma cada llamada (x-daemon-secret) y declara quién es el actor (rol y plan);
 * Node toma el uid del token de Firebase y valida la propiedad de cada servidor con sus datos.
 */
class NodeProxyController extends Controller
{
    public function __construct(private AccesoServidor $accesos)
    {
    }

    /** Rutas que crean contenedores: reciben los límites del plan y exigen email verificado. */
    private const RUTAS_DEPLOY = ['api/project/create', 'api/project/clone'];

    /** Gestor de archivos: solo con un plan que incluya la función "archivos" (config/planes.php) o staff. */
    private static function esDeArchivos(string $ruta): bool
    {
        return str_starts_with($ruta, 'api/files/');
    }

    /** @return array{nombre: string, memoria_mb: int, cpu_cores: int, almacenamiento_gb: int, max_jugadores: int|null, heap_mb: int|null, servidores_max: int}|null */
    private function limitesDelPlan(Cliente $cliente): ?array
    {
        $plan = $cliente->suscripcionActiva()->with('plan')->first()?->plan;
        $heap = $plan ? (Catalogo::plan((string) $plan->nombre)['heap_mb'] ?? null) : null;

        return $plan ? [
            'nombre' => $plan->nombre,
            'memoria_mb' => (int) $plan->memoria_mb,
            'cpu_cores' => (int) $plan->cpu_cores,
            'almacenamiento_gb' => (int) $plan->almacenamiento_gb,
            'max_jugadores' => $plan->max_jugadores === null ? null : (int) $plan->max_jugadores,
            // Heap de la JVM, si el catálogo lo fija (config/planes.php; Redstone: 6144). Sin él, Node usa el 80 % de la RAM.
            'heap_mb' => $heap === null ? null : (int) $heap,
            // Un servidor por suscripción vigente (CLAUDE.md: usuarios -> suscripciones -> servidores, 1:1). Lo hace cumplir Node,
            // que es quien conoce los servidores y los cuenta en una sección crítica sin carreras.
            'servidores_max' => max(1, Suscripcion::where('cliente_id', $cliente->id)->vigentes()->count()),
        ] : null;
    }

    public function proxyToNode(Request $request, string $path)
    {
        /** @var Cliente|null $user */
        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'No autenticado'], 401);
        }

        $ruta = $request->path();
        // Segunda barrera: el cliente HTTP colapsa "../" al reenviar, así que una ruta con ".." o con caracteres codificados
        // ("%2e", "%2f") podría salir del prefijo pedido hacia /api/admin, /api/internal o /daemon de Node. Nunca se reenvía.
        if (str_contains($ruta, '..') || str_contains($ruta, '%') || str_contains(rawurldecode($ruta), '..')) {
            return response()->json(['error' => 'Ruta inválida.'], 400);
        }
        $esStaff = in_array($user->role, ['ceo', 'admin', 'soporte'], true);
        $planNombre = $user->suscripcionActiva()->with('plan')->first()?->plan?->nombre;

        // Mine AI ya no pasa por acá: la atiende MineAiController (créditos y servicio Python), con su ruta propia.
        if (self::esDeArchivos($ruta) && ! $esStaff && ! Catalogo::tieneFuncion($planNombre, 'archivos')) {
            return response()->json(['success' => false, 'error' => 'El gestor de archivos necesita un plan activo.'], 403);
        }

        // Sin el secreto compartido el proxy queda cerrado antes de consultar nada al demonio.
        if ((string) config('services.daemon.secret') === '') {
            report(new \RuntimeException('NODE_SECRET_KEY no configurado: el proxy hacia Node queda cerrado.'));

            return response()->json(['error' => 'Servicio no disponible.'], 503);
        }

        // Acceso a un servidor: dueño, invitado con el permiso exacto o ceo/admin. Cualquier otro caso se corta acá, con 403.
        if (PermisosServidor::esRutaDeServidor($ruta) && ($bloqueo = $this->autorizarServidor($request, $user, $ruta))) {
            return $bloqueo;
        }

        // El uid, los límites y los invitados nunca los define el navegador.
        $data = $request->except(['uid', 'plan', 'cuenta', 'invitado', 'duenoUsername']);
        if (in_array($ruta, self::RUTAS_DEPLOY, true)) {
            if ($request->attributes->get('email_verified') !== true) {
                return response()->json(['success' => false, 'message' => 'Verificá tu email antes de desplegar un servidor.'], 403);
            }
            // Sin suscripción vigente (nunca la tuvo, venció o la prueba terminó) no se despliega: Node ya no inventa un plan por defecto.
            $limites = $this->limitesDelPlan($user);
            if ($limites === null) {
                return response()->json(['success' => false, 'codigo' => 'plan_requerido', 'message' => 'Necesitás un plan activo para desplegar un servidor.'], 402);
            }
            $data['plan'] = $limites;
            // Cuenta comercial del dueño (Azure SQL): queda en el registro del servidor en MongoDB, sin datos personales.
            $suscripcionId = $user->suscripcionActiva()->value('id');
            $data['cuenta'] = ['cliente_id' => (int) $user->id, 'suscripcion_id' => $suscripcionId === null ? null : (int) $suscripcionId];
        }

        $salida = $this->reenviar($request, $user, $ruta, $data, $esStaff, (string) $planNombre);

        return in_array($ruta, self::RUTAS_DEPLOY, true) ? $this->siNoHayLugar($user, $ruta, $salida) : $salida;
    }

    /** Horas entre dos avisos a Discord por la misma suscripción sin lugar (los reintentos del cliente no llenan el canal). */
    private const HORAS_ENTRE_AVISOS = 6;

    /**
     * Node no tiene lugar para el servidor (503 sin_capacidad): el cliente ve un mensaje amable en vez del error técnico y, si
     * su suscripción es paga (no prueba, con un pago del plan completado), se avisa al canal de ventas de Discord. Cualquier
     * otra respuesta pasa igual.
     */
    private function siNoHayLugar(Cliente $user, string $ruta, $salida)
    {
        if ($salida->getStatusCode() !== 503) {
            return $salida;
        }
        $cuerpo = json_decode((string) $salida->getContent(), true);
        if (! is_array($cuerpo) || ($cuerpo['codigo'] ?? null) !== 'sin_capacidad') {
            return $salida;
        }

        $sus = $user->suscripcionActiva()->with('plan')->first();
        $paga = $sus !== null && ! $sus->enPrueba()
            && $sus->pagos()->where('estado', 'completado')->where(fn ($q) => $q->whereNull('concepto')->orWhere('concepto', 'plan'))->exists();

        $avisado = false;
        if ($paga) {
            $clave = 'aviso-sin-capacidad:'.$sus->id;
            if (Cache::has($clave)) {
                $avisado = true; // ya se avisó hace poco
            } elseif (app(AvisoVentaDiscord::class)->sinCapacidad($user, (string) (Catalogo::plan((string) $sus->plan?->nombre)['titulo'] ?? $sus->plan?->nombre ?? '—'), (int) $sus->id, $ruta === 'api/project/clone' ? 'clonar' : 'crear')) {
                Cache::put($clave, true, now()->addHours(self::HORAS_ENTRE_AVISOS));
                $avisado = true;
            }
        }

        $mensaje = $avisado
            ? 'Tu plan está activo, pero en este momento no tenemos lugar para crear tu servidor. Ya le avisamos al equipo y te vamos a contactar a la brevedad.'
            : 'En este momento no tenemos lugar para crear tu servidor. Probá de nuevo en un rato o escribinos desde Soporte.';

        return response()->json(['success' => false, 'codigo' => 'sin_capacidad', 'message' => $mensaje, 'equipo_avisado' => $avisado], 503);
    }

    /**
     * Quién puede actuar sobre un servidor. Un invitado solo hace lo que su fila de permisos autoriza (lo que no figura en la
     * matriz se rechaza); quien no es invitado tiene que ser el dueño (lo sabe el demonio) o ceo/admin. Devuelve la respuesta 403
     * (o 422 si el pedido es ambiguo) o null si puede seguir. El demonio vuelve a verificar todo con la cabecera x-accesos.
     */
    private function autorizarServidor(Request $request, Cliente $user, string $ruta): ?\Illuminate\Http\JsonResponse
    {
        $enQuery = $request->query('serverId');
        $enCuerpo = $request->isJson() ? $request->json('serverId') : null;
        if (is_string($enQuery) && is_string($enCuerpo) && $enQuery !== $enCuerpo) {
            return response()->json(['success' => false, 'error' => 'serverId inconsistente.'], 422); // el demonio y Laravel tienen que leer el mismo
        }
        $serverId = is_string($enCuerpo) ? $enCuerpo : (is_string($enQuery) ? $enQuery : '');
        if ($serverId === '') {
            return null; // sin serverId el demonio responde 400
        }
        if (in_array($user->role, ['ceo', 'admin'], true)) {
            return null;
        }

        $acceso = $this->accesos->acceso($user, $serverId);
        if ($acceso) {
            $exigidos = PermisosServidor::requeridos($request->method(), $ruta, $request->input() + $request->query());
            if ($exigidos === null) {
                return response()->json(['success' => false, 'error' => 'Solo el dueño del servidor puede hacer esto.'], 403);
            }
            if (! PermisosServidor::alcanza($exigidos, $acceso->permisosEfectivos())) {
                return response()->json(['success' => false, 'error' => 'No tenés permiso para hacer esto en este servidor.'], 403);
            }

            return null;
        }

        $uidDueno = $this->accesos->duenoUid($serverId);
        if ($uidDueno !== null && ! $this->accesos->esDueno($user, $serverId)) {
            return response()->json(['success' => false, 'error' => 'No tenés permisos sobre este servidor.'], 403);
        }

        return null; // dueño, o el demonio no conoce el servidor (responde él)
    }

    private function reenviar(Request $request, Cliente $user, string $ruta, array $data, bool $esStaff, string $planNombre)
    {
        $secret = (string) config('services.daemon.secret');
        if ($secret === '') {
            report(new \RuntimeException('NODE_SECRET_KEY no configurado: el proxy hacia Node queda cerrado.'));

            return response()->json(['error' => 'Servicio no disponible.'], 503);
        }

        $metodo = strtoupper($request->method());
        $cliente = Http::withToken((string) $request->bearerToken())
            ->withHeaders([
                'x-daemon-secret' => $secret,
                'x-staff-role' => $esStaff ? $user->role : 'usuario',
                'x-plan' => (string) $planNombre,
                // Funciones del plan que el demonio vuelve a exigir (gestor de archivos). La lista sale de config/planes.php.
                'x-funciones' => implode(',', array_filter(Catalogo::FUNCIONES, fn (string $f) => Catalogo::tieneFuncion($planNombre, $f))),
                'x-accesos' => $this->accesos->cabecera($user),
                // Zona de Hielo: días de retención (ZONA_HIELO_DIAS_RETENCION), para la fecha "disponible hasta" del panel.
                'x-retencion-dias' => (string) \App\Services\ZonaHielo::dias(),
                'X-Forwarded-For' => $request->ip(),
            ])
            ->timeout(60);

        $nodeUrl = rtrim((string) config('services.daemon.url'), '/');

        // Subida de archivos: el cuerpo viaja crudo (binario) y los parámetros por query string.
        // Si el demonio no responde (caído, red o Tailscale), 503 con un mensaje claro en vez de un 500.
        try {
            $response = $ruta === 'api/files/upload'
                ? $cliente->withBody($request->getContent(), 'application/octet-stream')
                    ->post($nodeUrl.'/'.$ruta.'?'.http_build_query($request->only(['serverId', 'path', 'name'])))
                : $cliente->send($metodo, $nodeUrl.'/'.$ruta, $metodo === 'GET' ? ['query' => $data] : ['json' => $data]);
        } catch (ConnectionException $e) {
            report(new \RuntimeException('El demonio Node no responde: '.$e->getMessage()));

            return response()->json(['success' => false, 'codigo' => 'nodo_no_disponible', 'error' => NodeClient::NO_DISPONIBLE, 'message' => NodeClient::NO_DISPONIBLE], 503);
        }

        $salida = response($response->body(), $response->status())
            ->header('Content-Type', $response->header('Content-Type') ?: 'application/json');
        if ($response->header('Content-Disposition')) {
            $salida->header('Content-Disposition', $response->header('Content-Disposition'));
        }

        return $salida;
    }
}
