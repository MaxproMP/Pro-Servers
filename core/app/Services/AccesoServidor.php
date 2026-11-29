<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AccesoCompartido;
use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Suscripcion;
use Illuminate\Support\Facades\Cache;

/**
 * Quién es quién sobre un servidor del demonio Node: el dueño lo sabe solo el demonio (sus datos viven allá); los invitados y sus
 * permisos viven en SQL Server (tabla accesos_compartidos). Laravel firma cada llamada con el secreto compartido.
 */
class AccesoServidor
{
    public function __construct(private NodeClient $node)
    {
    }

    /** UID de Firebase del dueño, o null si el demonio no responde o no conoce ese servidor. El dueño nunca cambia: se recuerda 60 s. */
    public function duenoUid(string $serverId): ?string
    {
        $clave = "srv:dueno:{$serverId}";
        if (is_string($uid = Cache::get($clave))) {
            return $uid;
        }
        $r = $this->node->get('/api/internal/dueno', ['serverId' => $serverId], 8);
        $uid = $r['ok'] ? ($r['data']['uid'] ?? null) : null;
        if (is_string($uid) && $uid !== '') {
            Cache::put($clave, $uid, 60);

            return $uid;
        }

        return null;
    }

    public function esDueno(Cliente $cliente, string $serverId): bool
    {
        $uid = $this->duenoUid($serverId);

        return $uid !== null && filled($cliente->firebase_uid) && hash_equals($uid, (string) $cliente->firebase_uid);
    }

    public function acceso(Cliente $cliente, string $serverId): ?AccesoCompartido
    {
        return AccesoCompartido::where('servidor_id', $serverId)->where('invitado_id', $cliente->id)->first();
    }

    /**
     * Cabecera x-accesos para el demonio: todos los servidores donde la cuenta es invitada, con sus permisos y el usuario del dueño
     * (base64 de un JSON; el demonio solo la acepta si viene firmada con el secreto). Nunca incluye correos ni datos personales.
     */
    public function cabecera(Cliente $cliente): string
    {
        $mapa = [];
        foreach (AccesoCompartido::where('invitado_id', $cliente->id)->with('creadoPor:id,username')->limit(200)->get() as $a) {
            $mapa[$a->servidor_id] = ['p' => $a->permisosEfectivos(), 'o' => $a->creadoPor?->username];
        }

        return base64_encode(json_encode($mapa, JSON_THROW_ON_ERROR));
    }

    /** Pide al demonio cortar ya las consolas en vivo de esa cuenta en ese servidor (si falla, el demonio las revalida solo cada 30 s). */
    public function avisarCambio(string $serverId, ?string $firebaseUid): void
    {
        if (blank($firebaseUid)) {
            return;
        }
        try {
            $this->node->post('/api/internal/acceso-cambiado', ['serverId' => $serverId, 'uid' => $firebaseUid], 8);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Si la cuenta es dueña de algún servidor en el demonio. null si no se sabe (sin cuenta de Firebase o el demonio no
     * respondió): quien la use no debe mostrar nada en ese caso.
     */
    public function tieneServidorPropio(Cliente $cliente): ?bool
    {
        if (! filled($cliente->firebase_uid)) {
            return null;
        }
        $r = $this->node->get('/api/internal/servidores-propios', ['uid' => (string) $cliente->firebase_uid], 5);
        $n = $r['ok'] ? ($r['data']['cantidad'] ?? null) : null;

        return is_int($n) ? $n > 0 : null;
    }

    /**
     * "Preparando tu servidor" (entrega manual): plan pago con un pago de plan confirmado y todavía sin servidor propio.
     * Se apaga solo cuando el servidor queda asignado a la cuenta. La prueba gratis no cuenta (el cliente crea el suyo).
     */
    public function preparandoServidor(Cliente $cliente, ?Suscripcion $sub): bool
    {
        if (! $sub || $sub->trial_ends_at !== null
            || ! Pago::where('suscripcion_id', $sub->id)->where('concepto', 'plan')->where('estado', 'completado')->exists()) {
            return false;
        }

        return $this->tieneServidorPropio($cliente) === false;
    }
}
