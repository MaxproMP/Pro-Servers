<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Plan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use MercadoPago\Client\Payment\PaymentClient;
use MercadoPago\Client\Preference\PreferenceClient;
use MercadoPago\Exceptions\MPApiException;
use MercadoPago\MercadoPagoConfig;

/**
 * Cliente del SDK oficial de Mercado Pago. Las credenciales salen siempre del entorno (services.mercadopago.*)
 * y nunca se escriben en el código ni en los logs. El modo (prueba/productivas) lo decide el dueño con MP_MODO:
 * la cuenta del token debe corresponder al modo (prueba/productivas) o se corta todo antes de crear nada.
 */
class MercadoPagoService
{
    private readonly string $modo;

    private readonly bool $cuentaDePrueba;

    public function __construct()
    {
        $this->modo = strtolower(trim((string) config('services.mercadopago.modo', 'prueba')));
        $token = trim((string) config('services.mercadopago.access_token'));

        if (! in_array($this->modo, ['prueba', 'productivas'], true)) {
            throw new ConfiguracionMercadoPagoException('MP_MODO debe ser "prueba" o "productivas".');
        }
        if ($token === '') {
            throw new ConfiguracionMercadoPagoException('Falta MP_ACCESS_TOKEN.');
        }
        // El prefijo del token no distingue sandbox de producción: se le pregunta a Mercado Pago de quién es la cuenta.
        $esCuentaDePrueba = $this->cuentaDePrueba = $this->cuentaEsDePrueba($token);
        if ($esCuentaDePrueba !== ($this->modo === 'prueba')) {
            throw new ConfiguracionMercadoPagoException($this->modo === 'prueba'
                ? 'MP_MODO=prueba pero el token es de una cuenta real.'
                : 'MP_MODO=productivas pero el token es de una cuenta de prueba.');
        }

        MercadoPagoConfig::setAccessToken($token);
    }

    /**
     * GET /users/me: cuenta de prueba si test_data.test_user es true o el tag test_user está presente.
     * Se cachea 1 hora por huella del token (nunca el token); si la caché falla se avisa en el log y se sigue, y si la consulta falla no se cobra nada.
     */
    private function cuentaEsDePrueba(string $token): bool
    {
        $clave = 'mp.cuenta_prueba.'.sha1($token);
        try {
            $cacheado = Cache::get($clave);
        } catch (\Throwable $e) { // la caché es solo una optimización: si falla, se consulta igual
            Log::warning('MP: no se pudo leer la caché de la verificación de cuenta', ['error' => $e->getMessage()]);
            $cacheado = null;
        }
        if (is_bool($cacheado)) {
            return $cacheado;
        }

        try {
            $r = Http::withToken($token)->acceptJson()->timeout(10)->get('https://api.mercadopago.com/users/me');
        } catch (\Throwable $e) {
            Log::error('MP: no se pudo verificar la cuenta (users/me)', ['error' => $e->getMessage()]);
            throw new ConfiguracionMercadoPagoException('No se pudo verificar la cuenta de Mercado Pago.');
        }
        if (! $r->successful() || ! is_array($r->json())) {
            Log::error('MP: users/me respondió con error', ['http' => $r->status()]);
            throw new ConfiguracionMercadoPagoException('No se pudo verificar la cuenta de Mercado Pago.');
        }

        $j = $r->json();
        $esPrueba = ($j['test_data']['test_user'] ?? false) === true || in_array('test_user', (array) ($j['tags'] ?? []), true);
        try {
            Cache::put($clave, $esPrueba, 3600);
        } catch (\Throwable $e) {
            Log::warning('MP: no se pudo guardar la caché de la verificación de cuenta', ['error' => $e->getMessage()]);
        }

        return $esPrueba;
    }

    /** Resultado de users/me para el token configurado (verificado en el constructor). */
    public function cuentaVendedoraEsDePrueba(): bool
    {
        return $this->cuentaDePrueba;
    }

    public function esProductivas(): bool
    {
        return $this->modo === 'productivas';
    }

    public function esPrueba(): bool
    {
        return $this->modo === 'prueba';
    }

    /**
     * Cuerpo de la preferencia: cobra en ARS (precio del plan en USD por la tasa MP_TASA_ARS) y apunta
     * al webhook y a las páginas de retorno del dominio público.
     *
     * @return array<string, mixed>
     */
    public function cuerpoPreferencia(Plan $plan, int $ciclo, float $montoUsd, string $referencia, ?string $email): array
    {
        $tasa = (float) config('services.mercadopago.tasa_ars');
        if ($tasa <= 0) {
            throw new ConfiguracionMercadoPagoException('Falta MP_TASA_ARS (pesos por dólar).');
        }
        $base = rtrim((string) config('app.url'), '/');
        // El plan y el ciclo viajan en las URLs de retorno. Si el pago falla se vuelve al checkout con ese plan y un aviso (no activa nada).
        $retorno = '?'.http_build_query(['plan' => $plan->nombre, 'ciclo' => $ciclo]);

        return [
            'items' => [[
                'id' => (string) $plan->id,
                'title' => 'ProServers Plan '.ucfirst($plan->nombre).' x '.$ciclo.' '.($ciclo === 1 ? 'mes' : 'meses'),
                'quantity' => 1,
                'currency_id' => 'ARS',
                'unit_price' => \App\Support\Cobro::montoArs($montoUsd),
            ]],
            ...(filled($email) ? ['payer' => ['email' => $email]] : []),
            'external_reference' => $referencia,
            'notification_url' => $base.'/api/webhooks/mercadopago',
            'back_urls' => ['success' => $base.'/pago/exito'.$retorno, 'pending' => $base.'/pago/pendiente'.$retorno, 'failure' => $base.'/checkout.html?'.http_build_query(['plan' => $plan->nombre, 'ciclo' => $ciclo, 'estado' => 'error'])],
            'auto_return' => 'approved',
        ];
    }

    /** Consultas de Mine AI (paquete o cantidad personalizada): mismo cobro en ARS y mismo webhook; los retornos vuelven al panel
     *  (/index.html: "/" es la portada y ahí no se mostraría el aviso de la compra). */
    public function cuerpoPreferenciaCreditos(int $consultas, float $montoUsd, string $referencia, ?string $email): array
    {
        $cuerpo = $this->cuerpoPreferencia(new Plan(['nombre' => 'creditos']), 1, $montoUsd, $referencia, $email);
        $base = rtrim((string) config('app.url'), '/');
        $cuerpo['items'][0]['id'] = 'creditos-'.$consultas;
        $cuerpo['items'][0]['title'] = 'ProServers Mine AI: '.$consultas.' consultas';
        $cuerpo['back_urls'] = ['success' => $base.'/index.html?creditos=ok', 'pending' => $base.'/index.html?creditos=pendiente', 'failure' => $base.'/index.html?creditos=error'];

        return $cuerpo;
    }

    public function crearPreferenciaCreditos(int $consultas, float $montoUsd, string $referencia, ?string $email): string
    {
        return $this->crearDesdeCuerpo($this->cuerpoPreferenciaCreditos($consultas, $montoUsd, $referencia, $email));
    }

    /** Crea la preferencia y devuelve la URL del checkout: sandbox_init_point en prueba, init_point en productivas. */
    public function crearPreferencia(Plan $plan, int $ciclo, float $montoUsd, string $referencia, ?string $email): string
    {
        return $this->crearDesdeCuerpo($this->cuerpoPreferencia($plan, $ciclo, $montoUsd, $referencia, $email));
    }

    private function crearDesdeCuerpo(array $cuerpo): string
    {
        $preferencia = (new PreferenceClient())->create($cuerpo);
        $url = $this->esPrueba() ? $preferencia->sandbox_init_point : $preferencia->init_point;

        if (! is_string($url) || $url === '') {
            throw new \RuntimeException('Mercado Pago no devolvió la URL del checkout.');
        }

        return $url;
    }

    /**
     * Consulta el pago a la API de Mercado Pago (el cuerpo del webhook nunca se toma como verdad).
     * null si el pago no existe; cualquier otro error se propaga para que MP reintente.
     *
     * @return array{status: ?string, external_reference: ?string, transaction_amount: float, currency_id: ?string, payment_type_id: ?string, live_mode: ?bool}|null
     */
    public function obtenerPago(string $id): ?array
    {
        try {
            $p = (new PaymentClient())->get((int) $id);
        } catch (MPApiException $e) {
            if ($e->getApiResponse()->getStatusCode() === 404) {
                return null;
            }
            throw $e;
        }

        return [
            'status' => $p->status,
            'external_reference' => $p->external_reference,
            'transaction_amount' => (float) $p->transaction_amount,
            'currency_id' => $p->currency_id,
            'payment_type_id' => $p->payment_type_id,
            'live_mode' => isset($p->live_mode) ? (bool) $p->live_mode : null,
        ];
    }

    /**
     * GET /v1/chargebacks/{id}. null si no existe; cualquier otro error se propaga (MP reintenta).
     *
     * @return array{id: string, pagos: list<string>, monto: ?float, moneda: ?string, coverage_applied: ?bool, documentacion_requerida: ?bool, vence_documentacion: ?string, live_mode: ?bool}|null
     */
    public function obtenerContracargo(string $id): ?array
    {
        $d = $this->getApi('/v1/chargebacks/'.rawurlencode($id));
        if ($d === null) {
            return null;
        }

        return [
            'id' => (string) ($d['id'] ?? $id),
            'pagos' => array_values(array_map('strval', array_filter((array) ($d['payments'] ?? []), fn ($x) => is_scalar($x) && ctype_digit((string) $x)))),
            'monto' => isset($d['amount']) ? (float) $d['amount'] : null,
            'moneda' => $d['currency'] ?? null,
            'coverage_applied' => isset($d['coverage_applied']) ? (bool) $d['coverage_applied'] : null,
            'documentacion_requerida' => isset($d['documentation_required']) ? (bool) $d['documentation_required'] : null,
            'vence_documentacion' => isset($d['date_documentation_deadline']) ? (string) $d['date_documentation_deadline'] : null,
            'live_mode' => isset($d['live_mode']) ? (bool) $d['live_mode'] : null,
        ];
    }

    /**
     * GET /post-purchase/v1/claims/{id}. null si no existe; cualquier otro error se propaga (MP reintenta).
     *
     * @return array{id: string, pago: ?string, recurso: ?string, tipo: ?string, etapa: ?string, estado: ?string, motivo: ?string}|null
     */
    public function obtenerReclamo(string $id): ?array
    {
        $d = $this->getApi('/post-purchase/v1/claims/'.rawurlencode($id));
        if ($d === null) {
            return null;
        }
        $recurso = isset($d['resource_id']) ? (string) $d['resource_id'] : null;

        return [
            'id' => (string) ($d['id'] ?? $id),
            'pago' => ($d['resource'] ?? 'payment') === 'payment' && $recurso !== null && ctype_digit($recurso) ? $recurso : null,
            'recurso' => isset($d['resource']) ? (string) $d['resource'] : null,
            'tipo' => isset($d['type']) ? (string) $d['type'] : null,
            'etapa' => isset($d['stage']) ? (string) $d['stage'] : null,
            'estado' => isset($d['status']) ? (string) $d['status'] : null,
            'motivo' => isset($d['reason_id']) ? (string) $d['reason_id'] : null,
        ];
    }

    /** GET a la API de MP con el token del entorno (nunca se registra). null con 404; otro error lanza excepción. */
    private function getApi(string $ruta): ?array
    {
        $r = Http::withToken(trim((string) config('services.mercadopago.access_token')))->acceptJson()->timeout(10)
            ->get('https://api.mercadopago.com'.$ruta);
        if ($r->status() === 404) {
            return null;
        }
        if (! $r->successful() || ! is_array($r->json())) {
            throw new \RuntimeException('MP respondió '.$r->status().' a '.$ruta);
        }

        return $r->json();
    }
}
