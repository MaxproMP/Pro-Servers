<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\LlaveAcceso;
use App\Services\AuditLogService;
use App\Services\PasskeyException;
use App\Services\PasskeyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Kreait\Laravel\Firebase\Facades\Firebase;

/**
 * Llaves de acceso (passkeys): registrar, listar, renombrar y eliminar (con sesión y, si el 2FA está activo, ya verificado:
 * el middleware corta con 403 las rutas que no son de verificación mientras el segundo paso esté pendiente) y entrar con una
 * llave (ruta pública: la firma de la llave es la credencial). Toda acción queda en la auditoría.
 */
class PasskeyController extends Controller
{
    /** Claim que marca una sesión de Firebase iniciada con llave de acceso; lo lee FirebaseTokenMiddleware. */
    public const CLAIM_SESION = 'ps_passkey';

    public function __construct(private PasskeyService $passkeys, private AuditLogService $audit)
    {
    }

    public function listar(): JsonResponse
    {
        $llaves = LlaveAcceso::where('cliente_id', Auth::id())->orderBy('created_at')->get()
            ->map(fn (LlaveAcceso $l) => $this->resumen($l))->values();

        return response()->json(['success' => true, 'llaves' => $llaves, 'maximo' => (int) config('passkeys.max_por_cuenta')]);
    }

    public function opcionesRegistro(): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'opciones' => $this->passkeys->opcionesRegistro(Auth::user())]);
        } catch (PasskeyException $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function registrar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'credencial' => ['required', 'array'],
            'nombre' => ['nullable', 'string', 'max:60', 'regex:/^[^\x00-\x1F\x7F<>]*$/u'],
        ]);
        $cliente = Auth::user();

        try {
            $llave = $this->passkeys->registrar($cliente, $datos['credencial'], $datos['nombre'] ?? null);
        } catch (PasskeyException $e) {
            $this->auditar('passkey.registro_fallido', $cliente, ['motivo' => $e->motivo]);

            return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
        }
        $this->auditar('passkey.registrada', $cliente, ['llave_id' => $llave->id]);

        return response()->json(['success' => true, 'llave' => $this->resumen($llave)], 201);
    }

    public function renombrar(Request $request, int $id): JsonResponse
    {
        $nombre = trim($request->validate(['nombre' => ['required', 'string', 'min:1', 'max:60', 'regex:/^[^\x00-\x1F\x7F<>]+$/u']])['nombre']);
        $llave = LlaveAcceso::where('cliente_id', Auth::id())->findOrFail($id);
        $llave->update(['nombre' => $nombre]);
        $this->auditar('passkey.renombrada', Auth::user(), ['llave_id' => $llave->id]);

        return response()->json(['success' => true, 'llave' => $this->resumen($llave)]);
    }

    public function eliminar(int $id): JsonResponse
    {
        $llave = LlaveAcceso::where('cliente_id', Auth::id())->findOrFail($id);
        $llave->delete();
        $this->auditar('passkey.eliminada', Auth::user(), ['llave_id' => $id]);

        return response()->json(['success' => true]);
    }

    /** Pública: desafío para entrar con una llave (sin escribir el correo). */
    public function opcionesLogin(): JsonResponse
    {
        return response()->json(['success' => true] + $this->passkeys->opcionesLogin());
    }

    /**
     * Pública: verifica la firma de la llave y entrega un token personalizado de Firebase para que el navegador inicie
     * sesión con signInWithCustomToken. El token lleva el claim ps_passkey: una llave exige verificación de usuario
     * (PIN, huella o rostro), así que la sesión no vuelve a pedir el segundo paso del 2FA.
     */
    public function login(Request $request): JsonResponse
    {
        $datos = $request->validate(['sesion' => ['required', 'string', 'size:40'], 'credencial' => ['required', 'array']]);

        try {
            $llave = $this->passkeys->iniciarSesion($datos['sesion'], $datos['credencial']);
            $cliente = Cliente::find($llave->cliente_id); // las cuentas dadas de baja (soft delete) no entran
            if (! $cliente || ! $cliente->firebase_uid) {
                throw new PasskeyException('No se pudo iniciar sesión con esa llave.', 'cuenta_no_disponible');
            }
            $token = Firebase::auth()->createCustomToken($cliente->firebase_uid, [self::CLAIM_SESION => true])->toString();
        } catch (PasskeyException $e) {
            $this->auditarSinCuenta('passkey.login_fallido', ['motivo' => $e->motivo]);

            return response()->json(['success' => false, 'error' => 'No se pudo iniciar sesión con esa llave.'], 401);
        } catch (\Throwable $e) {
            report($e);
            $this->auditarSinCuenta('passkey.login_fallido', ['motivo' => 'token_'.class_basename($e)]);

            return response()->json(['success' => false, 'error' => 'No se pudo iniciar sesión con esa llave.'], 500);
        }

        $this->auditar('passkey.login', $cliente, ['llave_id' => $llave->id]);

        return response()->json(['success' => true, 'token' => $token]);
    }

    private function resumen(LlaveAcceso $l): array
    {
        return ['id' => $l->id, 'nombre' => $l->nombre, 'creada' => $l->created_at?->toIso8601String(), 'ultimo_uso' => $l->ultimo_uso_at?->toIso8601String()];
    }

    private function auditar(string $evento, Cliente $cliente, array $payload = []): void
    {
        try {
            $this->audit->record($evento, 'cliente', (string) $cliente->id, null, ['cliente_id' => $cliente->id] + $payload);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Intento fallido sin cuenta identificada: no se registra ninguna credencial ni dato del intento, solo el motivo. */
    private function auditarSinCuenta(string $evento, array $payload): void
    {
        try {
            $this->audit->record($evento, 'anonimo', null, null, $payload + ['ip' => request()->ip()]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
