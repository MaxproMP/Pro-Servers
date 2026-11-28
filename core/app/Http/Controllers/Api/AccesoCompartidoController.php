<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccesoCompartido;
use App\Models\Cliente;
use App\Models\PermisosServidor;
use App\Services\AccesoServidor;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Compartir acceso a un servidor: invitar, cambiar permisos y quitar. Solo el dueño administra; un invitado ve su propio acceso y
 * puede salir. Del invitado solo se muestra el usuario (nunca correo ni datos personales). Cada cambio queda en la auditoría.
 */
class AccesoCompartidoController extends Controller
{
    private const MSG_SIN_CUENTA = 'No encontramos una cuenta activa con ese usuario o correo.';

    public function __construct(private AccesoServidor $accesos, private AuditLogService $audit)
    {
    }

    private function serverId(Request $request): string
    {
        return $request->validate(['serverId' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/']])['serverId'];
    }

    private function noEsDueno(Cliente $user, string $serverId, string $accion): JsonResponse
    {
        $this->auditar('server.acceso.denegado', $user, $serverId, ['accion' => $accion]);

        return response()->json(['success' => false, 'error' => 'Solo el dueño del servidor puede administrar el acceso compartido.'], 403);
    }

    public function listar(Request $request): JsonResponse
    {
        /** @var Cliente $user */
        $user = $request->user();
        $serverId = $this->serverId($request);
        $propio = $this->accesos->acceso($user, $serverId);

        if ($propio) {
            return $this->respuesta(false, $propio->creadoPor?->username, [$propio], $user);
        }
        if (! $this->accesos->esDueno($user, $serverId)) {
            return response()->json(['success' => false, 'error' => 'No tenés permisos sobre este servidor.'], 403);
        }

        $filas = AccesoCompartido::where('servidor_id', $serverId)->with('invitado:id,username')->orderBy('id')->get();

        return $this->respuesta(true, $user->username, $filas->all(), $user);
    }

    public function invitar(Request $request): JsonResponse
    {
        /** @var Cliente $user */
        $user = $request->user();
        $data = $request->validate([
            'serverId' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/'],
            'usuario' => ['required', 'string', 'max:255'],
            'permisos' => ['sometimes', 'array'],
            'permisos.*' => ['string'],
        ]);
        $serverId = $data['serverId'];
        if (! $this->accesos->esDueno($user, $serverId)) {
            return $this->noEsDueno($user, $serverId, 'invitar');
        }
        if ($error = $this->errorPermisos($data['permisos'] ?? [])) {
            return $error;
        }
        // Compartir el panel es una función del plan (Hierro en adelante). Los invitados que ya existen no se tocan.
        $planDueno = $user->suscripcionActiva()->with('plan')->first()?->plan?->nombre;
        if (! in_array($user->role, ['ceo', 'admin', 'soporte'], true) && ! \App\Support\Catalogo::tieneFuncion($planDueno, 'compartir')) {
            return response()->json(['success' => false, 'codigo' => 'plan_sin_compartir', 'error' => 'Compartir el panel está disponible desde el Plan Hierro.'], 403);
        }

        // Mismo mensaje y mismo código para "no existe", "congelada" o "sin cuenta de acceso": no se revela cuál es el caso.
        $q = strtolower(ltrim(trim($data['usuario']), '@'));
        $invitado = Cliente::where(str_contains($q, '@') ? 'email' : 'username', $q)->first();
        if (! $invitado || $invitado->estado === 'congelado' || blank($invitado->firebase_uid)) {
            return response()->json(['success' => false, 'error' => self::MSG_SIN_CUENTA], 404);
        }
        if ($invitado->id === $user->id) {
            return response()->json(['success' => false, 'error' => 'Ya sos el dueño de este servidor.'], 422);
        }

        // El tope de 10 y el alta se deciden juntos y de a uno por servidor: dos invitaciones simultáneas no lo superan.
        $resultado = Cache::lock("acceso:{$serverId}", 10)->block(5, function () use ($serverId, $invitado, $user, $data) {
            if (AccesoCompartido::where('servidor_id', $serverId)->where('invitado_id', $invitado->id)->exists()) {
                return response()->json(['success' => false, 'error' => "@{$invitado->username} ya tiene acceso."], 409);
            }
            if (AccesoCompartido::where('servidor_id', $serverId)->count() >= AccesoCompartido::MAX_POR_SERVIDOR) {
                return response()->json(['success' => false, 'error' => 'Máximo '.AccesoCompartido::MAX_POR_SERVIDOR.' invitados por servidor.'], 422);
            }

            return AccesoCompartido::create([
                'servidor_id' => $serverId,
                'invitado_id' => $invitado->id,
                'creado_por_id' => $user->id,
                'permisos' => $this->normalizar($data['permisos'] ?? []),
            ]);
        });
        if ($resultado instanceof JsonResponse) {
            return $resultado;
        }

        $this->auditar('server.acceso.invitado', $user, $serverId, ['invitado' => $invitado->username, 'permisos' => $resultado->permisos]);
        $resultado->setRelation('invitado', $invitado);

        return response()->json(['success' => true, 'member' => $this->miembro($resultado, $user)], 201);
    }

    public function permisos(Request $request): JsonResponse
    {
        /** @var Cliente $user */
        $user = $request->user();
        $data = $request->validate([
            'serverId' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/'],
            'memberId' => ['required', 'integer'],
            'permisos' => ['present', 'array'],
            'permisos.*' => ['string'],
        ]);
        if (! $this->accesos->esDueno($user, $data['serverId'])) {
            return $this->noEsDueno($user, $data['serverId'], 'permisos');
        }
        if ($error = $this->errorPermisos($data['permisos'])) {
            return $error;
        }
        $fila = AccesoCompartido::where('servidor_id', $data['serverId'])->with('invitado:id,username,firebase_uid')->find($data['memberId']);
        if (! $fila) {
            return response()->json(['success' => false, 'error' => 'Ese usuario no tiene acceso.'], 404);
        }

        $antes = $fila->permisosEfectivos();
        $fila->update(['permisos' => $this->normalizar($data['permisos'])]);
        $this->auditar('server.acceso.permisos_cambiados', $user, $data['serverId'], [
            'invitado' => $fila->invitado?->username, 'antes' => $antes, 'despues' => $fila->permisos,
        ]);
        $this->accesos->avisarCambio($data['serverId'], $fila->invitado?->firebase_uid);

        return response()->json(['success' => true, 'member' => $this->miembro($fila, $user)]);
    }

    public function quitar(Request $request): JsonResponse
    {
        /** @var Cliente $user */
        $user = $request->user();
        $data = $request->validate([
            'serverId' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/'],
            'memberId' => ['required', 'integer'],
        ]);
        $serverId = $data['serverId'];
        $fila = AccesoCompartido::where('servidor_id', $serverId)->with('invitado:id,username,firebase_uid')->find($data['memberId']);

        // Un invitado solo puede salir él mismo; para quitar a otro hay que ser el dueño.
        $esPropio = $fila && (int) $fila->invitado_id === (int) $user->id;
        if (! $esPropio && ! $this->accesos->esDueno($user, $serverId)) {
            return $this->noEsDueno($user, $serverId, 'quitar');
        }
        if (! $fila) {
            return response()->json(['success' => false, 'error' => 'Ese usuario no tiene acceso.'], 404);
        }

        $fila->delete();
        $this->auditar('server.acceso.quitado', $user, $serverId, ['invitado' => $fila->invitado?->username, 'salio_solo' => $esPropio]);
        $this->accesos->avisarCambio($serverId, $fila->invitado?->firebase_uid);

        return response()->json(['success' => true]);
    }

    /** @param list<string> $claves */
    private function errorPermisos(array $claves): ?JsonResponse
    {
        foreach ($claves as $clave) {
            if (in_array($clave, PermisosServidor::SOLO_DUENO, true)) {
                return response()->json(['success' => false, 'error' => 'Ese permiso es solo del dueño y no se puede conceder.'], 422);
            }
            if (! PermisosServidor::esClave($clave)) {
                return response()->json(['success' => false, 'error' => 'Permiso desconocido.'], 422);
            }
        }

        return null;
    }

    /** @param list<string> $claves @return list<string> */
    private function normalizar(array $claves): array
    {
        return array_values(array_intersect(PermisosServidor::DELEGABLES, $claves));
    }

    /** @param list<AccesoCompartido> $filas */
    private function respuesta(bool $esDueno, ?string $owner, array $filas, Cliente $yo): JsonResponse
    {
        return response()->json([
            'success' => true,
            'esDueno' => $esDueno,
            'owner' => $owner,
            'permisosAplicados' => true,
            'maximo' => AccesoCompartido::MAX_POR_SERVIDOR,
            'soloDueno' => PermisosServidor::SOLO_DUENO,
            'members' => array_map(fn (AccesoCompartido $a) => $this->miembro($a, $yo), $filas),
        ]);
    }

    /** Solo el usuario y los permisos: ni correo ni UID de Firebase ni ningún dato personal. */
    private function miembro(AccesoCompartido $a, Cliente $yo): array
    {
        return [
            'id' => $a->id,
            'username' => $a->invitado?->username ?? $yo->username,
            'permisos' => $a->permisosEfectivos(),
            'agregado' => $a->created_at?->toIso8601String(),
            'yo' => (int) $a->invitado_id === (int) $yo->id,
        ];
    }

    private function auditar(string $evento, Cliente $actor, string $serverId, array $payload): void
    {
        try {
            $this->audit->record($evento, 'cliente', (string) $actor->id, $serverId, $payload);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
