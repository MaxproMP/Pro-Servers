<?php

use App\Models\Cliente;
use App\Models\Plan;
use App\Models\Suscripcion;
use Kreait\Laravel\Firebase\Facades\Firebase;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/** Token de Firebase simulado; cada test elige uid, email, si el email está verificado y el auth_time (momento del inicio de sesión) y claims extra (p. ej. los de un token personalizado). */
function tokenFirebase(string $uid, string $email, bool $verificado = true, int $authTime = 1, array $extra = []): array
{
    $claims = ['sub' => $uid, 'email' => $email, 'name' => 'Test User', 'email_verified' => $verificado, 'auth_time' => $authTime] + $extra;
    $token = new class($claims) {
        public function __construct(private array $c) {}
        public function claims(): object { $c = $this->c; return new class($c) { public function __construct(private array $c) {} public function get(string $k) { return $this->c[$k] ?? null; } }; }
    };
    $auth = new class($token) { public function __construct(private object $t) {} public function verifyIdToken(string $jwt): object { return $this->t; } };
    Firebase::swap(new class($auth) { public function __construct(private object $a) {} public function auth(): object { return $this->a; } });

    return ['Authorization' => 'Bearer tok-'.$uid];
}

function conPlan(string $uid, string $plan): Cliente
{
    $c = Cliente::where('firebase_uid', $uid)->firstOrFail();
    Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', $plan)->value('id'), 'estado' => 'activa', 'ciclo_meses' => 1]);

    return $c;
}

/**
 * Mercado Pago en modo prueba con el SDK reemplazado por un doble: ninguna llamada sale a la red.
 * El doble responde crearPreferencia con una URL sandbox; obtenerPago se declara con mpPago().
 */
function fakeMp(): \Mockery\MockInterface
{
    config([
        'services.pagos_activos' => true,
        'services.mercadopago.modo' => 'prueba',
        'services.mercadopago.access_token' => 'TEST-token',
        'services.mercadopago.webhook_secret' => 'mp-secret',
        'services.mercadopago.tasa_ars' => 1000,
    ]);
    $mp = \Mockery::mock(\App\Services\MercadoPagoService::class);
    $mp->shouldReceive('crearPreferencia')->andReturn('https://sandbox.mp.test/pay')->byDefault();
    app()->instance(\App\Services\MercadoPagoService::class, $mp);

    return $mp;
}

/** Datos del pago que "devuelve" Mercado Pago para un id de notificación. */
function mpPago(\Mockery\MockInterface $mp, string $id, array $datos): void
{
    $mp->shouldReceive('obtenerPago')->with($id)->andReturn($datos + [
        'status' => 'approved', 'external_reference' => null, 'transaction_amount' => 0.0, 'currency_id' => 'ARS', 'payment_type_id' => 'credit_card', 'live_mode' => false,
    ]);
}

/** Total en ARS que el checkout muestra para un plan y ciclo (misma función que el cobro); 1.0 si falta la tasa. */
function arsDe(string $plan, int $ciclo): float
{
    $usd = \App\Support\Catalogo::precio($plan, $ciclo) ?? 1.0;

    return \App\Support\Cobro::montoArs($usd) ?? 1.0;
}
