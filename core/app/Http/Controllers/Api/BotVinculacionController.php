<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Support\Idioma;
use App\Http\Controllers\Controller;
use App\Mail\VinculacionCodigoMail;
use App\Models\Cliente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Lo llama el bot de Discord (con el secreto compartido) para mandar el código de un solo uso al correo registrado.
 * El código lo genera y lo valida el bot; acá solo se envía, y siempre se responde igual para no revelar si el correo existe.
 */
final class BotVinculacionController extends Controller
{
    public function enviarCodigo(Request $request): JsonResponse
    {
        $secret = (string) config('services.daemon.secret');
        if ($secret === '' || ! hash_equals($secret, (string) $request->header('x-daemon-secret'))) {
            return response()->json(['error' => 'Acceso denegado.'], 403);
        }

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'codigo' => ['required', 'digits:6'],
        ]);

        $cliente = Cliente::where('email', $data['email'])->first();
        if ($cliente) {
            try {
                Mail::to($cliente->email)->locale(Idioma::de($cliente))->send(new VinculacionCodigoMail((string) ($cliente->username ?: 'cliente'), $data['codigo']));
            } catch (\Throwable $e) {
                Log::warning('No se pudo enviar el código de vinculación', ['cliente' => $cliente->id, 'error' => $e->getMessage()]);
            }
        }

        return response()->json(['status' => 'ok']);
    }

    /**
     * El demonio pregunta a qué cuenta pertenece un discord_id. Devuelve solo el uid del dueño;
     * una cuenta sin vincular o congelada responde 403 (mismo mensaje, no se revela cuál).
     */
    public function resolverDueno(Request $request): JsonResponse
    {
        $secret = (string) config('services.daemon.secret');
        if ($secret === '' || ! hash_equals($secret, (string) $request->header('x-daemon-secret'))) {
            return response()->json(['error' => 'Acceso denegado.'], 403);
        }

        $data = $request->validate(['discord_id' => ['required', 'string', 'regex:/^\d{17,20}$/']]);

        $cliente = Cliente::where('discord_id', $data['discord_id'])->first();
        if (! $cliente || blank($cliente->firebase_uid) || $cliente->estado === 'congelado') {
            return response()->json(['error' => 'Cuenta no vinculada o no disponible.'], 403);
        }

        return response()->json(['uid' => $cliente->firebase_uid]);
    }
}
