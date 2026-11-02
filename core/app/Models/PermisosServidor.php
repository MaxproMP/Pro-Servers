<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Matriz de permisos del acceso compartido (la misma que muestra el panel) y qué exige cada ruta del demonio.
 * Una copia equivalente vive en backend/lib/permisos.js: el demonio la vuelve a aplicar (defensa en profundidad y consola en vivo).
 * Un invitado solo puede hacer lo que esta tabla permite: lo que no figura se rechaza (403), nunca se deja pasar.
 */
final class PermisosServidor
{
    /** Grupos y claves tal como los muestra el panel. */
    public const GRUPOS = [
        'Control' => ['iniciar', 'detener', 'consola', 'registro', 'jugadores'],
        'Opciones' => ['opciones', 'tunel', 'reinstalar', 'duplicar', 'compartir'],
        'Archivos' => ['archivos', 'mundos', 'plugins', 'respaldos', 'software'],
    ];

    /** Nunca se delegan: son del dueño (administrar el acceso, duplicar y reinstalar, que reemplazan o copian el servidor). */
    public const SOLO_DUENO = ['compartir', 'duplicar', 'reinstalar'];

    /** Lo que puede conceder el dueño. */
    public const DELEGABLES = ['iniciar', 'detener', 'consola', 'registro', 'jugadores', 'opciones', 'tunel', 'archivos', 'mundos', 'plugins', 'respaldos', 'software'];

    /** Rutas del demonio que actúan sobre un servidor (método + ruta) → permiso exigido a un invitado. '' = solo ser invitado. */
    private const RUTAS = [
        'GET api/server/status' => '',
        'GET api/server/stats' => '',
        'GET api/project/deploy-status' => '',
        'POST api/server/start' => 'iniciar',
        'POST api/server/stop' => 'detener',
        'POST api/server/restart' => 'detener',
        'POST api/server/command' => 'consola',
        'POST api/server/mine-ai' => 'registro',
        'GET api/server/players' => 'jugadores',
        'GET api/server/settings' => 'opciones',
        'POST api/server/settings' => 'opciones', // cambiar la versión además exige "software": lo aplica el demonio, que conoce la versión actual
        'GET api/server/network' => 'tunel',
        'POST api/server/network/reset' => 'tunel',
        'GET api/server/playitlogs' => 'tunel',
        'POST api/project/ip' => 'tunel',
    ];

    public static function esClave(string $clave): bool
    {
        return in_array($clave, array_merge(...array_values(self::GRUPOS)), true);
    }

    /** ¿La ruta actúa sobre un servidor (y por lo tanto exige ser dueño, invitado con permiso o staff)? */
    public static function esRutaDeServidor(string $ruta): bool
    {
        return str_starts_with($ruta, 'api/server/') || str_starts_with($ruta, 'api/files/')
            || in_array($ruta, ['api/project/deploy-status', 'api/project/ip', 'api/project/delete', 'api/project/clone'], true);
    }

    /**
     * Qué permisos exige una acción a un invitado. null = el invitado NO puede hacerla (solo el dueño, o ruta desconocida).
     *
     * @param  array<string, mixed>  $entrada  serverId y path/from/to/name según la ruta
     * @return list<string>|null
     */
    public static function requeridos(string $metodo, string $ruta, array $entrada = []): ?array
    {
        if (str_starts_with($ruta, 'api/files/')) {
            return self::requeridosArchivos(substr($ruta, strlen('api/files/')), $entrada);
        }
        $clave = self::RUTAS[strtoupper($metodo).' '.$ruta] ?? null;

        return $clave === null ? null : ($clave === '' ? [] : [$clave]);
    }

    /** @return list<string>|null */
    private static function requeridosArchivos(string $accion, array $e): ?array
    {
        $rutas = match ($accion) {
            'list', 'content', 'download', 'save', 'mkdir', 'delete' => [(string) ($e['path'] ?? '')],
            'upload' => [self::unir((string) ($e['path'] ?? ''), (string) ($e['name'] ?? ''))],
            'rename' => [(string) ($e['from'] ?? $e['path'] ?? ''), (string) ($e['to'] ?? '')],
            default => null,
        };
        if ($rutas === null) {
            return null;
        }

        $claves = [];
        foreach ($rutas as $r) {
            if (in_array('..', explode('/', str_replace('\\', '/', $r)), true)) {
                return null; // el demonio también la rechaza; un invitado ni siquiera llega
            }
            $claves = array_merge($claves, self::permisosDeArchivo($r));
        }

        return array_values(array_unique($claves));
    }

    private static function unir(string $dir, string $nombre): string
    {
        return trim($dir, '/') === '' ? $nombre : rtrim($dir, '/').'/'.$nombre;
    }

    /**
     * Categoría de una ruta del gestor de archivos → permiso. Se clasifica por el primer tramo de la ruta (sin distinguir mayúsculas):
     * mundos (world*, worlds), plugins (plugins, mods), respaldos (backups, respaldos), software (jar, scripts de arranque, libraries,
     * versions, cache) y archivos (todo lo demás). La raíz alcanza con cualquiera de los cinco permisos de archivos.
     *
     * @return list<string> permisos aceptables: basta uno si la lista es de la raíz; ver permiteArchivos()
     */
    public static function permisosDeArchivo(string $ruta): array
    {
        $partes = array_values(array_filter(explode('/', str_replace('\\', '/', trim($ruta))), fn ($p) => $p !== '' && $p !== '.'));
        if ($partes === []) {
            return ['*archivos'];
        }
        $primero = strtolower($partes[0]);

        return match (true) {
            (bool) preg_match('/^worlds?($|[_-])/', $primero) => ['mundos'],
            in_array($primero, ['plugins', 'mods'], true) => ['plugins'],
            in_array($primero, ['backups', 'backup', 'respaldos'], true) => ['respaldos'],
            in_array($primero, ['libraries', 'versions', 'cache', 'bedrock_server'], true) => ['software'],
            count($partes) === 1 && (bool) preg_match('/\.(jar|sh|bat)$/', $primero) => ['software'],
            default => ['archivos'],
        };
    }

    /**
     * ¿Alcanzan los permisos concedidos para lo exigido? "*archivos" (raíz) se cumple con cualquiera de los cinco de archivos.
     *
     * @param  list<string>  $exigidos
     * @param  list<string>  $concedidos
     */
    public static function alcanza(array $exigidos, array $concedidos): bool
    {
        foreach ($exigidos as $clave) {
            if ($clave === '*archivos') {
                if (array_intersect(['archivos', 'mundos', 'plugins', 'respaldos', 'software'], $concedidos) === []) {
                    return false;
                }
            } elseif (! in_array($clave, $concedidos, true)) {
                return false;
            }
        }

        return true;
    }
}
