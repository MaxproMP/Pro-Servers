<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Services\AccesoServidor;
use App\Services\NodeClient;
use App\Services\ZonaHielo;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Descarga de los archivos de un servidor en un ZIP (Zona de Hielo o servidor detenido).
 * No pasa por NodeProxyController porque ese proxy arma la respuesta entera en memoria: acá el ZIP viaja en streaming.
 * No exige plan activo (justamente es para quien lo perdió). Solo el dueño: ni invitados ni staff. El demonio vuelve a
 * verificar el dueño, el estado del servidor y el plazo (410 cuando venció).
 */
class ZonaHieloController extends Controller
{
    public function descargar(Request $request, AccesoServidor $accesos)
    {
        /** @var Cliente $user */
        $user = $request->user();
        $serverId = $request->query('serverId');
        if (! is_string($serverId) || $serverId === '' || strlen($serverId) > 100) {
            return response()->json(['success' => false, 'error' => 'Falta serverId.'], 400);
        }
        if (! $accesos->esDueno($user, $serverId)) {
            return response()->json(['success' => false, 'error' => 'Solo el dueño de la cuenta puede descargar los archivos del servidor.'], 403);
        }
        $secreto = (string) config('services.daemon.secret');
        if ($secreto === '') {
            report(new \RuntimeException('NODE_SECRET_KEY no configurado: la descarga queda cerrada.'));

            return response()->json(['error' => 'Servicio no disponible.'], 503);
        }

        try {
            $r = Http::withToken((string) $request->bearerToken())
                ->withHeaders([
                    'x-daemon-secret' => $secreto,
                    'x-staff-role' => 'usuario', // la descarga es del dueño: el rol de staff no suma nada acá
                    'x-retencion-dias' => (string) ZonaHielo::dias(),
                    'X-Forwarded-For' => $request->ip(),
                ])
                ->withOptions(['stream' => true])
                ->connectTimeout(10)
                ->timeout(0)
                ->get(rtrim((string) config('services.daemon.url'), '/').'/api/server/descarga', ['serverId' => $serverId]);
        } catch (ConnectionException $e) {
            report(new \RuntimeException('El demonio Node no responde: '.$e->getMessage()));

            return response()->json(['success' => false, 'codigo' => 'nodo_no_disponible', 'error' => NodeClient::NO_DISPONIBLE], 503);
        }

        if (! $r->successful()) {
            return response($r->body(), $r->status())->header('Content-Type', 'application/json');
        }

        $cuerpo = $r->toPsrResponse()->getBody();

        return new StreamedResponse(function () use ($cuerpo) {
            set_time_limit(0);
            while (! $cuerpo->eof()) {
                echo $cuerpo->read(1024 * 256);
                flush();
                if (connection_aborted()) {
                    break;
                }
            }
            $cuerpo->close();
        }, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => $r->header('Content-Disposition') ?: 'attachment; filename="servidor-archivos.zip"',
            'Cache-Control' => 'no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
