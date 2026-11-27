<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Ualá Bis, API Cobros Online v2. Endpoints y campos según la documentación oficial:
 * - Ambientes:      https://developers.ualabis.com.ar/v2/ambientes
 * - Autenticación:  https://developers.ualabis.com.ar/v2/authentication/create  (POST /auth/token)
 * - Crear orden:    https://developers.ualabis.com.ar/v2/orders/create          (POST /checkout)
 * - Consultar:      https://developers.ualabis.com.ar/v2/orders/get             (GET /orders/{uuid})
 * - Webhook:        https://developers.ualabis.com.ar/v2/orders/create/webhook  (sin firma documentada: se reconsulta la orden)
 */
final class UalaService
{
    private const AUTH = ['prueba' => 'https://auth.stage.developers.ar.ua.la/v2/api', 'productivas' => 'https://auth.developers.ar.ua.la/v2/api'];

    private const CHECKOUT = ['prueba' => 'https://checkout.stage.developers.ar.ua.la/v2/api', 'productivas' => 'https://checkout.developers.ar.ua.la/v2/api'];

    /** Límites de monto de la API ("Minimum amount is 100.00", "Maximum amount is 9999999.00"). */
    public const MONTO_MIN = 100.0;

    public const MONTO_MAX = 9999999.0;

    /** Habilitado por flag y con las tres credenciales cargadas. */
    public static function configurado(): bool
    {
        $c = config('services.uala');

        return ($c['habilitado'] ?? false) === true
            && in_array($c['modo'] ?? null, ['prueba', 'productivas'], true)
            && filled($c['username'] ?? null) && filled($c['client_id'] ?? null) && filled($c['client_secret_id'] ?? null);
    }

    private function modo(): string
    {
        return (string) config('services.uala.modo');
    }

    /** Token Bearer (vence a las 24 h según la doc): se guarda en caché hasta un minuto antes. */
    private function token(): string
    {
        $clave = 'uala:token:'.$this->modo().':'.sha1((string) config('services.uala.client_id'));

        return Cache::get($clave) ?? (function () use ($clave): string {
            $r = Http::timeout(15)->acceptJson()->post(self::AUTH[$this->modo()].'/auth/token', [
                'username' => (string) config('services.uala.username'),
                'client_id' => (string) config('services.uala.client_id'),
                'client_secret_id' => (string) config('services.uala.client_secret_id'),
                'grant_type' => 'client_credentials',
            ])->throw();
            $token = (string) $r->json('access_token');
            if ($token === '') {
                throw new \RuntimeException('Ualá no devolvió access_token.');
            }
            Cache::put($clave, $token, max(60, (int) $r->json('expires_in', 3600) - 60));

            return $token;
        })();
    }

    /**
     * Crea la orden de cobro y devuelve ['uuid' => ..., 'checkout_link' => ...].
     * El monto va en pesos como string con dos decimales separados por punto.
     */
    public function crearOrden(float $montoArs, string $descripcion, string $referencia, string $urlExito, string $urlFallo, string $urlAviso): array
    {
        $r = Http::timeout(20)->acceptJson()->withToken($this->token())->post(self::CHECKOUT[$this->modo()].'/checkout', [
            'amount' => number_format($montoArs, 2, '.', ''),
            'description' => $descripcion,
            'callback_success' => $urlExito,
            'callback_fail' => $urlFallo,
            'notification_url' => $urlAviso,
            'external_reference' => $referencia,
        ])->throw();

        $uuid = (string) $r->json('uuid');
        $link = (string) $r->json('links.checkout_link');
        if ($uuid === '' || ! str_starts_with($link, 'https://')) {
            throw new \RuntimeException('Respuesta de Ualá sin uuid o checkout_link.');
        }

        return ['uuid' => $uuid, 'checkout_link' => $link];
    }

    /** Estado real de la orden (APPROVED, PENDING, PROCESSED, REJECTED, REFUNDED) consultado a Ualá; null si no existe. */
    public function obtenerOrden(string $uuid): ?array
    {
        $r = Http::timeout(15)->acceptJson()->withToken($this->token())->get(self::CHECKOUT[$this->modo()].'/orders/'.rawurlencode($uuid));
        if ($r->status() === 404) {
            return null;
        }
        $r->throw();

        return [
            'uuid' => (string) $r->json('uuid'),
            'status' => strtoupper((string) $r->json('status')),
            'amount' => (float) $r->json('amount'),
            'external_reference' => (string) $r->json('external_reference'),
        ];
    }
}
