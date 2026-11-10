<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Support\Idioma;
use App\Http\Controllers\Controller;
use App\Mail\Recuperacion2faMail;
use App\Mail\SecurityAlertMail;
use App\Models\Cliente;
use App\Models\CodigoRespaldo2fa;
use App\Models\Recuperacion2fa;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorController extends Controller
{
    /** Fallos seguidos que bloquean la verificación, y cuánto dura el bloqueo (y la ventana de conteo). */
    private const MAX_FALLOS = 5;
    private const MINUTOS_BLOQUEO = 15;
    /** Un código TOTP vale hasta ~90 s (ventana ±1); se recuerda 150 s para que sirva una sola vez. */
    private const SEGUNDOS_CODIGO_USADO = 150;
    /** Para regenerar los códigos de respaldo el inicio de sesión de Firebase (auth_time) debe ser de hace menos de esto. */
    private const SEGUNDOS_LOGIN_RECIENTE = 300;

    public function __construct(private Google2FA $google2fa, private AuditLogService $audit)
    {
    }

    public function status(): JsonResponse
    {
        $cliente = Auth::user();
        $activo = !empty($cliente->google2fa_secret);

        // Solo la cantidad: los códigos en claro se muestran una única vez, al generarlos.
        return response()->json(['enabled' => $activo] + ($activo ? ['codigos_respaldo_restantes' => CodigoRespaldo2fa::restantes((int) $cliente->id)] : []));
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

        $codigos = DB::transaction(function () use ($cliente, $secret) {
            $cliente->forceFill(['google2fa_secret' => Crypt::encryptString($secret)])->save();

            return CodigoRespaldo2fa::generar((int) $cliente->id);
        });
        Cache::forget("2fa:pending:{$cliente->id}");
        $this->marcarVerificado($cliente->id, (int) $request->attributes->get('auth_time', 0));

        return response()->json(['success' => true, 'codigos_respaldo' => $codigos]);
    }

    /** Verifica la sesión con un código de la app o, si se perdió el teléfono, con un código de respaldo. */
    public function verify(Request $request): JsonResponse
    {
        $datos = $this->validarCodigoOrespaldo($request);
        $cliente = Auth::user();

        if (empty($cliente->google2fa_secret)) {
            return response()->json(['error' => 'El 2FA no está activo.'], 422);
        }
        if ($error = $this->verificarCualquiera((int) $cliente->id, $cliente->google2fa_secret, $datos)) {
            return $error;
        }

        $this->marcarVerificado($cliente->id, (int) $request->attributes->get('auth_time', 0));

        // Si entró con un código de respaldo, se le avisa cuántos le quedan para que genere nuevos a tiempo.
        return response()->json(['success' => true] + ($datos['backup_code'] !== null ? ['codigos_respaldo_restantes' => CodigoRespaldo2fa::restantes((int) $cliente->id)] : []));
    }

    public function disable(Request $request): JsonResponse
    {
        $datos = $this->validarCodigoOrespaldo($request);
        $cliente = Auth::user();

        if (empty($cliente->google2fa_secret)) {
            return response()->json(['error' => 'Código incorrecto.'], 422);
        }
        if ($error = $this->verificarCualquiera((int) $cliente->id, $cliente->google2fa_secret, $datos)) {
            return $error;
        }

        DB::transaction(function () use ($cliente) {
            $cliente->forceFill(['google2fa_secret' => null])->save();
            CodigoRespaldo2fa::olvidar((int) $cliente->id);
        });

        return response()->json(['success' => true]);
    }

    /**
     * Genera 10 códigos de respaldo nuevos y deja inservibles los anteriores. Exige las dos cosas a la vez:
     * un inicio de sesión reciente (auth_time de Firebase, porque quien entra con Google no tiene contraseña propia)
     * y un código actual de la app. Un código de respaldo no sirve para regenerar.
     */
    public function regenerarRespaldo(Request $request): JsonResponse
    {
        $code = $request->validate(['code' => 'required|digits:6'])['code'];
        $cliente = Auth::user();

        if (empty($cliente->google2fa_secret)) {
            return response()->json(['error' => 'El 2FA no está activo.'], 422);
        }

        $authTime = (int) $request->attributes->get('auth_time', 0);
        if ($authTime <= 0 || now()->timestamp - $authTime > self::SEGUNDOS_LOGIN_RECIENTE) {
            return response()->json([
                'error' => 'login_reciente_requerido',
                'message' => 'Por seguridad, volvé a iniciar sesión y probá de nuevo.',
            ], 403);
        }
        if ($error = $this->verificarCodigo((int) $cliente->id, Crypt::decryptString($cliente->google2fa_secret), $code)) {
            return $error;
        }

        return response()->json(['success' => true, 'codigos_respaldo' => CodigoRespaldo2fa::generar((int) $cliente->id)]);
    }

    /**
     * Recuperación sin soporte: manda al correo registrado un enlace de un solo uso (vence a los 30 min).
     * Se puede pedir con la sesión de Firebase ya iniciada aunque falte el segundo paso.
     */
    public function solicitarRecuperacion(): JsonResponse
    {
        $cliente = Auth::user();
        if (empty($cliente->google2fa_secret)) {
            return response()->json(['error' => 'Tu cuenta no tiene la verificación en dos pasos activa.'], 422);
        }

        $enviado = self::enviarEnlaceRecuperacion($cliente, 'usuario', null);
        $this->auditar('2fa.recuperacion.solicitada', $cliente, 'cliente', ['correo_enviado' => $enviado]);

        return response()->json(['success' => $enviado, 'minutos' => Recuperacion2fa::MINUTOS_VIGENCIA] + ($enviado ? [] : ['error' => 'No pudimos enviar el correo. Probá de nuevo en unos minutos.']), $enviado ? 200 : 502);
    }

    /**
     * Canjea el enlace del correo y desactiva el 2FA. Exige un inicio de sesión de Firebase de menos de 5 minutos
     * y que el enlace sea de esa misma cuenta: el correo solo no alcanza. Un enlace usado, vencido, inexistente o
     * ajeno recibe la misma respuesta; el motivo exacto queda solo en la auditoría.
     */
    public function recuperar(Request $request): JsonResponse
    {
        $token = $request->validate(['token' => 'required|string|min:20|max:100'])['token'];
        $cliente = Auth::user();

        $authTime = (int) $request->attributes->get('auth_time', 0);
        if ($authTime <= 0 || now()->timestamp - $authTime > self::SEGUNDOS_LOGIN_RECIENTE) {
            // No se consume el enlace: el usuario vuelve a iniciar sesión y lo usa de nuevo.
            $this->auditar('2fa.recuperacion.rechazada', $cliente, 'cliente', ['motivo' => 'login_no_reciente']);

            return response()->json([
                'error' => 'login_reciente_requerido',
                'message' => 'Para confirmar que sos vos, iniciá sesión de nuevo y abrí otra vez el enlace.',
            ], 403);
        }

        $resultado = Recuperacion2fa::canjear($token, (int) $cliente->id);
        if ($resultado !== 'ok') {
            $this->auditar('2fa.recuperacion.rechazada', $cliente, 'cliente', ['motivo' => $resultado]);

            return response()->json(['error' => 'Este enlace no es válido, venció o ya se usó. Pedí uno nuevo.'], 422);
        }

        DB::transaction(function () use ($cliente) {
            $cliente->forceFill(['google2fa_secret' => null])->save();
            CodigoRespaldo2fa::olvidar((int) $cliente->id);
        });
        self::olvidarSesiones((int) $cliente->id);
        $this->auditar('2fa.recuperacion.canjeada', $cliente, 'cliente', ['correo_aviso' => $this->avisarDesactivacion($cliente)]);

        return response()->json(['success' => true]);
    }

    /** Crea el enlace y lo manda al correo registrado. Lo usan el usuario y el panel de soporte (reenvío). */
    public static function enviarEnlaceRecuperacion(Cliente $cliente, string $origen, ?int $staffId): bool
    {
        $token = Recuperacion2fa::crear((int) $cliente->id, $origen, $staffId);
        $enlace = rtrim((string) config('services.public_url'), '/') . '/index.html#recuperar2fa=' . $token;

        try {
            Mail::to($cliente->email)->locale(Idioma::de($cliente))->send(new Recuperacion2faMail($cliente->nombre ?: $cliente->username, $enlace, Recuperacion2fa::MINUTOS_VIGENCIA, $origen === 'staff'));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    private function avisarDesactivacion(Cliente $cliente): bool
    {
        try {
            Mail::to($cliente->email)->locale(Idioma::de($cliente))->send(new SecurityAlertMail($cliente->nombre ?: $cliente->username, '2fa_desactivado', now()->format('d/m/Y H:i')));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /** Auditoría de cada intento de recuperación; un fallo de MongoDB nunca rompe el flujo. */
    private function auditar(string $evento, Cliente $cliente, string $actorType, array $payload = []): void
    {
        try {
            $this->audit->record($evento, $actorType, (string) $cliente->id, null, ['cliente_id' => $cliente->id] + $payload);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @return array{code: ?string, backup_code: ?string} */
    private function validarCodigoOrespaldo(Request $request): array
    {
        $d = $request->validate([
            'code' => ['required_without:backup_code', 'prohibits:backup_code', 'digits:6'],
            'backup_code' => ['required_without:code', 'string', 'regex:/^\d{4}[- ]?\d{4}$/'],
        ], ['backup_code.regex' => 'El código de respaldo tiene el formato 1234-5678.']);

        return ['code' => $d['code'] ?? null, 'backup_code' => $d['backup_code'] ?? null];
    }

    /** @param array{code: ?string, backup_code: ?string} $datos */
    private function verificarCualquiera(int $clienteId, string $secretCifrado, array $datos): ?JsonResponse
    {
        return $datos['backup_code'] !== null
            ? $this->verificarRespaldo($clienteId, $datos['backup_code'])
            : $this->verificarCodigo($clienteId, Crypt::decryptString($secretCifrado), (string) $datos['code']);
    }

    /** Un código de respaldo cuenta para el mismo bloqueo acumulado que los códigos de la app. */
    private function verificarRespaldo(int $clienteId, string $codigo): ?JsonResponse
    {
        if ($bloqueo = $this->respuestaBloqueo($clienteId)) {
            return $bloqueo;
        }

        $resultado = CodigoRespaldo2fa::consumir($clienteId, (string) CodigoRespaldo2fa::normalizar($codigo));
        if ($resultado === 'ok') {
            Cache::forget("2fa:fallos:{$clienteId}");

            return null;
        }

        $this->registrarFallo($clienteId);

        return response()->json(['error' => $resultado === 'usado' ? 'Ese código de respaldo ya se usó.' : 'Código de respaldo incorrecto.'], 422);
    }

    /**
     * null si el código es válido y queda consumido (un solo uso); si no, la respuesta de error.
     * Tras MAX_FALLOS fallos seguidos la cuenta queda bloqueada MINUTOS_BLOQUEO minutos, aun con un código correcto.
     */
    private function verificarCodigo(int $clienteId, string $secret, string $code): ?JsonResponse
    {
        if ($bloqueo = $this->respuestaBloqueo($clienteId)) {
            return $bloqueo;
        }

        $valido = $this->google2fa->verifyKey($secret, $code);
        // add() es atómico: si dos peticiones llegan con el mismo código, solo la primera lo consume.
        if ($valido && Cache::add("2fa:usado:{$clienteId}:{$code}", 1, now()->addSeconds(self::SEGUNDOS_CODIGO_USADO))) {
            Cache::forget("2fa:fallos:{$clienteId}");

            return null;
        }

        $this->registrarFallo($clienteId);

        return response()->json(['error' => $valido ? 'Ese código ya se usó. Esperá el siguiente.' : 'Código incorrecto.'], 422);
    }

    /** 429 si la cuenta está bloqueada por fallos seguidos; null si puede intentar. */
    private function respuestaBloqueo(int $clienteId): ?JsonResponse
    {
        $hasta = (int) Cache::get("2fa:bloqueo:{$clienteId}", 0);
        if ($hasta <= now()->timestamp) {
            return null;
        }
        $seg = $hasta - now()->timestamp;

        return response()->json([
            'error' => 'Demasiados intentos fallidos. Probá de nuevo en ' . (int) ceil($seg / 60) . ' min.',
            'retry_after' => $seg,
        ], 429)->header('Retry-After', (string) $seg);
    }

    private function registrarFallo(int $clienteId): void
    {
        $clave = "2fa:fallos:{$clienteId}";
        Cache::add($clave, 0, now()->addMinutes(self::MINUTOS_BLOQUEO));
        if (Cache::increment($clave) >= self::MAX_FALLOS) {
            Cache::put("2fa:bloqueo:{$clienteId}", now()->addMinutes(self::MINUTOS_BLOQUEO)->timestamp, now()->addMinutes(self::MINUTOS_BLOQUEO));
            Cache::forget($clave);
        }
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
