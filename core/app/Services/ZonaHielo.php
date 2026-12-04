<?php

declare(strict_types=1);

namespace App\Services;

use App\Mail\ZonaHieloAvisoMail;
use App\Models\Cliente;
use App\Models\Suscripcion;
use App\Support\Idioma;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Mail;

/**
 * Zona de Hielo: retención de los archivos de un servidor suspendido.
 *
 * - El día de congelado lo guarda el demonio (frozenAt). Los días se cuentan por fecha de Buenos Aires: con 10 días de
 *   retención, un servidor congelado el 3/12 se puede descargar hasta el 12/12 y sus archivos se eliminan el 13/12.
 *   El demonio usa la misma cuenta (backend/lib/zonaHielo.js) para cortar la descarga con 410.
 * - Avisos: el día 3 de suspensión (fecha exacta de eliminación) y el día anterior a la eliminación (día 9 con 10 días).
 * - Al cumplir los días de retención se eliminan solo los archivos del servidor. Nada comercial se borra (cliente, pagos,
 *   tickets, créditos): eso vive en Azure SQL y este servicio no lo toca.
 * - Solo aplica a cuentas sin ninguna suscripción activa. Una cuenta congelada a mano por el staff (clientes.estado =
 *   congelado) queda afuera: no puede entrar al panel a descargar, así que tampoco se le cuenta el plazo.
 */
final class ZonaHielo
{
    public const TZ = 'America/Argentina/Buenos_Aires';

    public const DIA_PRIMER_AVISO = 3;

    public const PANEL_URL = 'https://www.professional-servers.com.ar/index.html#resumen';

    public function __construct(private NodeClient $node, private AuditLogService $audit)
    {
    }

    /** ZONA_HIELO_DIAS_RETENCION (10 por defecto; fuera de 1..365 también 10). */
    public static function dias(): int
    {
        $n = (int) config('services.zona_hielo.dias_retencion', 10);

        return $n >= 1 && $n <= 365 ? $n : 10;
    }

    /** 00:00 (Buenos Aires) del día en que se eliminan los archivos. */
    public static function fechaEliminacion(string $frozenAt): CarbonImmutable
    {
        return CarbonImmutable::parse($frozenAt)->setTimezone(self::TZ)->startOfDay()->addDays(self::dias());
    }

    /** Día de suspensión: 0 el día del congelado, 1 el siguiente… (por fecha de Buenos Aires). */
    public static function diaDeSuspension(string $frozenAt, ?CarbonInterface $ahora = null): int
    {
        $desde = CarbonImmutable::parse($frozenAt)->setTimezone(self::TZ)->startOfDay();
        $hoy = CarbonImmutable::instance($ahora ?? now())->setTimezone(self::TZ)->startOfDay();

        return (int) round($desde->diffInDays($hoy, false));
    }

    /** Qué corresponde hoy: 'eliminar', 'aviso' (con el día) o null. */
    public static function accion(array $srv, ?CarbonInterface $ahora = null): ?array
    {
        $dia = self::diaDeSuspension((string) $srv['frozenAt'], $ahora);
        $avisos = array_map('intval', (array) ($srv['hieloAvisos'] ?? []));
        $ultimo = self::dias() - 1;
        if ($dia >= self::dias()) {
            return ['tipo' => 'eliminar', 'dia' => $dia];
        }
        if ($ultimo > self::DIA_PRIMER_AVISO && $dia >= $ultimo && ! in_array($ultimo, $avisos, true)) {
            return ['tipo' => 'aviso', 'dia' => $ultimo, 'ultimo' => true];
        }
        if ($dia >= self::DIA_PRIMER_AVISO && $dia < $ultimo && ! in_array(self::DIA_PRIMER_AVISO, $avisos, true)) {
            return ['tipo' => 'aviso', 'dia' => self::DIA_PRIMER_AVISO, 'ultimo' => false];
        }

        return null;
    }

    /** Servidores congelados según el demonio, o null si no responde. */
    public function congelados(): ?array
    {
        $r = $this->node->get('/api/admin/zona-hielo');

        return $r['ok'] && ($r['data']['success'] ?? false) === true ? (array) ($r['data']['servidores'] ?? []) : null;
    }

    /** Dueño del servidor en Azure SQL, solo si le corresponde la retención (sin plan activo y sin congelado manual). */
    public function clienteSujeto(array $srv): ?Cliente
    {
        $uid = (string) ($srv['dueno_uid'] ?? '');
        $cliente = $uid === '' ? null : Cliente::withTrashed()->where('firebase_uid', $uid)->first();
        if (! $cliente || $cliente->estado === 'congelado') {
            return null;
        }

        return Suscripcion::where('cliente_id', $cliente->id)->where('estado', 'activa')->exists() ? null : $cliente;
    }

    /** Manda el aviso y lo marca en el demonio. false si el correo o la marca fallaron (se reintenta en la próxima corrida). */
    public function avisar(array $srv, Cliente $cliente, int $dia, bool $ultimo): bool
    {
        $fecha = self::fechaEliminacion((string) $srv['frozenAt']);
        try {
            Mail::to($cliente->email)->locale(Idioma::de($cliente))->send(new ZonaHieloAvisoMail(
                (string) ($cliente->nombre ?: $cliente->username),
                (string) ($srv['name'] ?? $srv['id']),
                $fecha->format('d/m/Y'),
                $fecha->subDay()->format('d/m/Y'),
                $ultimo,
                self::PANEL_URL,
            ));
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
        $marca = $this->node->post('/api/admin/zona-hielo/aviso', ['serverId' => $srv['id'], 'dia' => $dia]);
        $this->auditar('zona_hielo.aviso_enviado', (string) $srv['id'], ['cliente_id' => $cliente->id, 'dia' => $dia, 'elimina_el' => $fecha->toDateString(), 'marcado' => $marca['ok']]);

        return $marca['ok'];
    }

    /** Pide al demonio eliminar los archivos (él vuelve a verificar el plazo) y registra el evento en audit_events. */
    public function eliminar(array $srv, ?Cliente $cliente, string $actor): bool
    {
        $r = $this->node->post('/api/admin/zona-hielo/eliminar', ['serverId' => $srv['id'], 'dias' => self::dias()], 300);
        $ok = $r['ok'] && ($r['data']['success'] ?? false) === true;
        $this->auditar($ok ? 'zona_hielo.archivos_eliminados' : 'zona_hielo.eliminacion_fallida', (string) $srv['id'], [
            'cliente_id' => $cliente?->id,
            'congelado_desde' => $srv['frozenAt'] ?? null,
            'dias_retencion' => self::dias(),
            'origen' => $actor,
            'nodo' => $ok ? ['entradas' => $r['data']['entradas'] ?? null] : ($r['data']['error'] ?? $r['status']),
        ], $actor);

        return $ok;
    }

    /** La auditoría (MongoDB) nunca interrumpe el proceso. */
    private function auditar(string $evento, string $serverId, array $payload, string $actor = 'zonahielo:procesar'): void
    {
        try {
            $this->audit->record($evento, 'system', $actor, $serverId, $payload);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
