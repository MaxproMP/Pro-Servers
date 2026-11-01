<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorController extends Controller
{
    /** Fallos seguidos que bloquean la verificación, y cuánto dura el bloqueo (y la ventana de conteo). */
    private const MAX_FALLOS = 5;
    private const MINUTOS_BLOQUEO = 15;
    /** Un código TOTP vale hasta ~90 s (ventana ±1); se recuerda 150 s para que sirva una sola vez. */
    private const SEGUNDOS_CODIGO_USADO = 150;

    public function __construct(private Google2FA $google2fa)
    {
    }

    public function status(): JsonResponse
    {
        return response()->json(['enabled' => !empty(Auth::user()->google2fa_secret)]);
    }

    /** Genera un secreto pendiente; solo se activa al confirmar un código válido. */
    public function setup(): JsonResponse
    {
        $cliente = Auth::user();
        if (!empty($cliente->google2fa_secret)) {
            return response()->json(['error' => 'El 2FA ya está activo.'], 409);
        }

        $secret = $this->google2fa->generateSecretKey();
        Cache::put("2fa:pending:{$cliente->id}", $secret, now()->addMinutes(10));

        return response()->json([
            'secret' => $secret,
            'otpauth_url' => $this->google2fa->getQRCodeUrl('ProServers', $cliente->email, $secret),
        ]);
    }

    public function enable(Request $request): JsonResponse
    {
        $code = $request->validate(['code' => 'required|digits:6'])['code'];
        $cliente = Auth::user();
        $secret = Cache::get("2fa:pending:{$cliente->id}");

        if (!$secret) {
            return response()->json(['error' => 'La configuración expiró. Vuelve a iniciar el proceso.'], 422);
        }
        if ($error = $this->verificarCodigo((int) $cliente->id, $secret, $code)) {
            return $error;
        }

        $cliente->forceFill(['google2fa_secret' => Crypt::encryptString($secret)])->save();
        Cache::forget("2fa:pending:{$cliente->id}");
        $this->marcarVerificado($cliente->id, (int) $request->attributes->get('auth_time', 0));

        return response()->json(['success' => true]);
    }

    public function verify(Request $request): JsonResponse
    {
        $code = $request->validate(['code' => 'required|digits:6'])['code'];
        $cliente = Auth::user();

        if (empty($cliente->google2fa_secret)) {
            return response()->json(['error' => 'El 2FA no está activo.'], 422);
        }
        if ($error = $this->verificarCodigo((int) $cliente->id, Crypt::decryptString($cliente->google2fa_secret), $code)) {
            return $error;
        }

        $this->marcarVerificado($cliente->id, (int) $request->attributes->get('auth_time', 0));

        return response()->json(['success' => true]);
    }

    public function disable(Request $request): JsonResponse
    {
        $code = $request->validate(['code' => 'required|digits:6'])['code'];
        $cliente = Auth::user();

        if (empty($cliente->google2fa_secret)) {
            return response()->json(['error' => 'Código incorrecto.'], 422);
        }
        if ($error = $this->verificarCodigo((int) $cliente->id, Crypt::decryptString($cliente->google2fa_secret), $code)) {
            return $error;
        }

        $cliente->forceFill(['google2fa_secret' => null])->save();

        return response()->json(['success' => true]);
    }

    /**
     * null si el código es válido y queda consumido (un solo uso); si no, la respuesta de error.
     * Tras MAX_FALLOS fallos seguidos la cuenta queda bloqueada MINUTOS_BLOQUEO minutos, aun con un código correcto.
     */
    private function verificarCodigo(int $clienteId, string $secret, string $code): ?JsonResponse
    {
        $hasta = (int) Cache::get("2fa:bloqueo:{$clienteId}", 0);
        if ($hasta > now()->timestamp) {
            $seg = $hasta - now()->timestamp;

            return response()->json([
                'error' => 'Demasiados intentos fallidos. Probá de nuevo en ' . (int) ceil($seg / 60) . ' min.',
                'retry_after' => $seg,
            ], 429)->header('Retry-After', (string) $seg);
        }

        $valido = $this->google2fa->verifyKey($secret, $code);
        // add() es atómico: si dos peticiones llegan con el mismo código, solo la primera lo consume.
        if ($valido && Cache::add("2fa:usado:{$clienteId}:{$code}", 1, now()->addSeconds(self::SEGUNDOS_CODIGO_USADO))) {
            Cache::forget("2fa:fallos:{$clienteId}");

            return null;
        }

        $clave = "2fa:fallos:{$clienteId}";
        Cache::add($clave, 0, now()->addMinutes(self::MINUTOS_BLOQUEO));
        if (Cache::increment($clave) >= self::MAX_FALLOS) {
            Cache::put("2fa:bloqueo:{$clienteId}", now()->addMinutes(self::MINUTOS_BLOQUEO)->timestamp, now()->addMinutes(self::MINUTOS_BLOQUEO));
            Cache::forget($clave);
        }

        return response()->json(['error' => $valido ? 'Ese código ya se usó. Esperá el siguiente.' : 'Código incorrecto.'], 422);
    }

    private function marcarVerificado(int $clienteId, int $authTime): void
    {
        Cache::put("2fa:{$clienteId}:{$authTime}", true, now()->addDays(30));

        $indice = array_slice((array) Cache::get("2fa:index:{$clienteId}", []), -50);
        $indice[] = $authTime;
        Cache::put("2fa:index:{$clienteId}", array_values(array_unique($indice)), now()->addDays(30));
    }

    /** Invalida todas las sesiones verificadas de un cliente (recovery de soporte). */
    public static function olvidarSesiones(int $clienteId): void
    {
        foreach ((array) Cache::get("2fa:index:{$clienteId}", []) as $authTime) {
            Cache::forget("2fa:{$clienteId}:{$authTime}");
        }
        Cache::forget("2fa:index:{$clienteId}");
        Cache::forget("2fa:pending:{$clienteId}");
        Cache::forget("2fa:fallos:{$clienteId}");
        Cache::forget("2fa:bloqueo:{$clienteId}");
    }
}
