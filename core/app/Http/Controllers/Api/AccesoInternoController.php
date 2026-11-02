<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccesoCompartido;
use App\Models\Cliente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Solo para el demonio Node (secreto compartido): qué permisos tiene una cuenta en un servidor, para la consola en vivo. */
final class AccesoInternoController extends Controller
{
    public function consultar(Request $request): JsonResponse
    {
        $secreto = (string) config('services.daemon.secret');
        if ($secreto === '' || ! hash_equals($secreto, (string) $request->header('x-daemon-secret'))) {
            return response()->json(['error' => 'Acceso denegado.'], 403);
        }
        $data = $request->validate(['serverId' => ['required', 'string', 'max:64'], 'uid' => ['required', 'string', 'max:128']]);

        $cliente = Cliente::where('firebase_uid', $data['uid'])->first();
        $acceso = $cliente ? AccesoCompartido::where('servidor_id', $data['serverId'])->where('invitado_id', $cliente->id)->first() : null;

        return response()->json(['permisos' => $acceso?->permisosEfectivos()]);
    }
}
