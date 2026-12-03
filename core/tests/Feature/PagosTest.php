<?php

use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use App\Mail\PaymentReceiptMail;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->mock(AuditLogService::class)->shouldReceive('record')->andReturn(new \App\Models\AuditEvent())->byDefault();
    config([
        'app.url' => 'https://proservers.test',
        'services.daemon.secret' => 's',
    ]);
    $this->mp = fakeMp();
    $this->h = tokenFirebase('uid-pay', 'pay@gmail.com');
    $this->postJson('/api/login', [], $this->h)->assertOk();
});

/** Notificación de MP firmada como la firma Mercado Pago (manifiesto id/request-id/ts). */
function notificarMp(string $paymentId, string $secret = 'mp-secret')
{
    $ts = '1700000000';
    $firma = hash_hmac('sha256', "id:{$paymentId};request-id:req-1;ts:{$ts};", $secret);

    return test()->postJson('/api/webhooks/mercadopago', ['type' => 'payment', 'data' => ['id' => $paymentId]], [
        'x-signature' => "ts={$ts},v1={$firma}", 'x-request-id' => 'req-1',
    ]);
}

function iniciarMp(int $ciclo = 3): Pago
{
    test()->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => $ciclo, 'monto_ars' => arsDe('oro', (int) $ciclo)], test()->h)
        ->assertOk()->assertJson(['redirect_url' => 'https://sandbox.mp.test/pay']);

    return Pago::latest('id')->firstOrFail();
}

it('Mercado Pago y tarjetas (dentro de Checkout Pro) quedan habilitados; Ualá sigue Próximamente', function () {
    $this->getJson('/api/checkout/pasarelas', $this->h)->assertOk()
        ->assertJson(['pasarelas' => ['mercadopago' => true, 'tarjeta' => true, 'uala' => false], 'tasa_ars' => 1000]);
});

it('con PAGOS_ACTIVOS=false el checkout responde 503, no crea nada y el botón queda en Próximamente', function () {
    config(['services.pagos_activos' => false]);
    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('pasarelas.mercadopago', false);
    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => arsDe('oro', (int) 1)], $this->h)->assertStatus(503);
    expect(Pago::count())->toBe(0)->and(Suscripcion::count())->toBe(0);
});

it('sin tasa, token o secret de webhook Mercado Pago no se ofrece', function () {
    foreach (['services.mercadopago.tasa_ars' => null, 'services.mercadopago.access_token' => '', 'services.mercadopago.webhook_secret' => ''] as $clave => $valor) {
        fakeMp();
        config([$clave => $valor]);
        $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('pasarelas.mercadopago', false);
    }
});

function cuentaMp(array $users): void
{
    \Illuminate\Support\Facades\Cache::flush();
    Http::fake(['api.mercadopago.com/users/me' => Http::response($users, 200)]);
}

function configMpReal(string $modo): void
{
    config(['services.pagos_activos' => true, 'services.mercadopago.modo' => $modo, 'services.mercadopago.access_token' => 'APP_USR-123',
        'services.mercadopago.webhook_secret' => 'x', 'services.mercadopago.tasa_ars' => 1000]);
    app()->forgetInstance(\App\Services\MercadoPagoService::class);
    app()->offsetUnset(\App\Services\MercadoPagoService::class);
}

it('una cuenta que no corresponde al modo corta con error de configuración y no crea nada', function (string $modo, array $cuenta) {
    configMpReal($modo);
    cuentaMp($cuenta);

    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => arsDe('oro', (int) 1)], $this->h)
        ->assertStatus(500)->assertJsonPath('error', 'Error de configuración del cobro. Avisá a soporte.');
    expect(Pago::count())->toBe(0)->and(Suscripcion::count())->toBe(0);
})->with([
    'modo prueba con cuenta real' => ['prueba', ['id' => 1, 'tags' => ['normal'], 'test_data' => ['test_user' => false]]],
    'modo productivas con cuenta de prueba' => ['productivas', ['id' => 1, 'tags' => ['test_user'], 'test_data' => ['test_user' => true]]],
    'modo inválido' => ['sandbox', ['id' => 1, 'test_data' => ['test_user' => true]]],
]);

it('si users/me falla no se crea pago y queda en log', function () {
    configMpReal('prueba');
    \Illuminate\Support\Facades\Cache::flush();
    Http::fake(['api.mercadopago.com/users/me' => Http::response(['message' => 'x'], 500)]);
    \Illuminate\Support\Facades\Log::spy();

    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => arsDe('oro', (int) 1)], $this->h)->assertStatus(500);
    expect(Pago::count())->toBe(0)->and(Suscripcion::count())->toBe(0);
    \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->with('MP: users/me respondió con error', \Mockery::type('array'));
});

it('si la caché no se puede leer ni escribir, avisa en el log y consulta users/me igual sin cortar el pago', function () {
    configMpReal('prueba');
    Http::fake(['api.mercadopago.com/users/me' => Http::response(['test_data' => ['test_user' => true]], 200)]);
    \Illuminate\Support\Facades\Cache::shouldReceive('get')->andThrow(new \ErrorException('Permission denied'));
    \Illuminate\Support\Facades\Cache::shouldReceive('put')->andThrow(new \ErrorException('Permission denied'));
    \Illuminate\Support\Facades\Log::spy();

    expect(new \App\Services\MercadoPagoService())->toBeInstanceOf(\App\Services\MercadoPagoService::class);

    Http::assertSentCount(1);
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('MP: no se pudo leer la caché de la verificación de cuenta', \Mockery::type('array'))->once();
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('MP: no se pudo guardar la caché de la verificación de cuenta', \Mockery::type('array'))->once();
});

it('con la caché rota y una cuenta real en modo prueba igual corta (el fallo de caché no relaja el control)', function () {
    configMpReal('prueba');
    Http::fake(['api.mercadopago.com/users/me' => Http::response(['test_data' => ['test_user' => false]], 200)]);
    \Illuminate\Support\Facades\Cache::shouldReceive('get')->andThrow(new \ErrorException('Permission denied'));
    \Illuminate\Support\Facades\Cache::shouldReceive('put')->andThrow(new \ErrorException('Permission denied'));

    expect(fn () => new \App\Services\MercadoPagoService())->toThrow(\App\Services\ConfiguracionMercadoPagoException::class);
});

it('identifica la cuenta de prueba por test_data.test_user o por el tag test_user', function (string $modo, array $cuenta) {
    configMpReal($modo);
    cuentaMp($cuenta);

    expect(new \App\Services\MercadoPagoService())->toBeInstanceOf(\App\Services\MercadoPagoService::class);
})->with([
    'prueba por test_data' => ['prueba', ['test_data' => ['test_user' => true]]],
    'prueba por tag (respaldo)' => ['prueba', ['tags' => ['user_product_seller', 'test_user']]],
    'productivas con cuenta real' => ['productivas', ['tags' => ['normal'], 'test_data' => ['test_user' => false]]],
]);

it('la preferencia cobra en ARS el precio del plan por la tasa y apunta al webhook y a las páginas de retorno', function () {
    cuentaMp(['test_data' => ['test_user' => true]]);
    config(['services.mercadopago.modo' => 'prueba', 'services.mercadopago.access_token' => 'TEST-abc', 'services.mercadopago.tasa_ars' => 1000]);
    $plan = Plan::where('nombre', 'oro')->firstOrFail();

    $cuerpo = (new \App\Services\MercadoPagoService())->cuerpoPreferencia($plan, 3, 40.5, 'PRO-REF', 'pay@gmail.com');

    expect($cuerpo['items'][0])->toMatchArray(['quantity' => 1, 'currency_id' => 'ARS', 'unit_price' => 40500.0])
        ->and($cuerpo['items'][0]['title'])->toContain('Oro')
        ->and($cuerpo['external_reference'])->toBe('PRO-REF')
        ->and($cuerpo['notification_url'])->toBe('https://proservers.test/api/webhooks/mercadopago')
        ->and($cuerpo['back_urls'])->toBe(['success' => 'https://proservers.test/pago/exito?plan=oro&ciclo=3', 'pending' => 'https://proservers.test/pago/pendiente?plan=oro&ciclo=3', 'failure' => 'https://proservers.test/checkout.html?plan=oro&ciclo=3&estado=error']);

    config(['services.mercadopago.tasa_ars' => null]);
    expect(fn () => (new \App\Services\MercadoPagoService())->cuerpoPreferencia($plan, 1, 15, 'X', null))
        ->toThrow(\App\Services\ConfiguracionMercadoPagoException::class, 'MP_TASA_ARS');
});

it('la preferencia de créditos de Mine AI cobra en ARS y vuelve al panel (no a la portada)', function () {
    cuentaMp(['test_data' => ['test_user' => true]]);
    config(['services.mercadopago.modo' => 'prueba', 'services.mercadopago.access_token' => 'TEST-abc', 'services.mercadopago.tasa_ars' => 1000]);

    $cuerpo = (new \App\Services\MercadoPagoService())->cuerpoPreferenciaCreditos(5000, 80.0, 'CRE-REF', null);

    expect($cuerpo['items'][0])->toMatchArray(['id' => 'creditos-5000', 'unit_price' => 80000.0, 'currency_id' => 'ARS'])
        ->and($cuerpo['external_reference'])->toBe('CRE-REF')
        ->and($cuerpo['back_urls'])->toBe(['success' => 'https://proservers.test/index.html?creditos=ok',
            'pending' => 'https://proservers.test/index.html?creditos=pendiente', 'failure' => 'https://proservers.test/index.html?creditos=error']);
});

it('una pasarela sin integración no crea pagos huérfanos', function () {
    $this->postJson('/api/checkout/uala', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => arsDe('oro', (int) 1)], $this->h)->assertStatus(503);
    expect(Pago::count())->toBe(0);
});

it('solo acepta los ciclos con descuento publicados', function () {
    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 2, 'monto_ars' => arsDe('oro', (int) 2)], $this->h)->assertStatus(422);
});

it('el pedido se calcula en servidor y se manda la referencia al SDK', function () {
    $this->mp->shouldReceive('crearPreferencia')->once()
        ->withArgs(fn ($plan, $ciclo, $monto, $ref, $email) => $plan->nombre === 'oro' && $ciclo === 3 && $monto === \App\Support\Catalogo::precio('oro', 3) && str_starts_with($ref, 'PRO-') && $email === 'pay@gmail.com')
        ->andReturn('https://sandbox.mp.test/pay');
    $pago = iniciarMp(3);

    expect((float) $pago->monto)->toBe(\App\Support\Catalogo::precio('oro', 3))->and($pago->estado)->toBe('pendiente')->and($pago->pasarela_pago)->toBe('mercadopago');
});

it('si MP falla, el pago queda fallido y la suscripción cancelada', function () {
    $this->mp->shouldReceive('crearPreferencia')->andThrow(new \RuntimeException('MP caído'));
    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => arsDe('oro', (int) 1)], $this->h)->assertStatus(502);

    expect(Pago::firstOrFail()->estado)->toBe('fallido')->and(Suscripcion::firstOrFail()->estado)->toBe('cancelada');
});

it('el webhook de MP rechaza firmas inválidas', function () {
    $pago = iniciarMp();
    notificarMp('123', 'otro-secret')->assertStatus(401);
    expect($pago->fresh()->estado)->toBe('pendiente');
});

it('un pago aprobado en MP activa la suscripción por su ciclo, una sola vez', function () {
    $pago = iniciarMp(3);
    mpPago($this->mp, '987', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 3)]);
    Http::fake(['*' => Http::response(['success' => true])]);

    notificarMp('987')->assertOk();
    $sub = $pago->suscripcion->fresh();
    expect($pago->fresh()->estado)->toBe('completado')->and($pago->fresh()->medio_pago)->toBe('tarjeta')
        ->and($sub->estado)->toBe('activa')
        ->and((int) round(now()->diffInMonths($sub->fecha_vencimiento)))->toBe(3);

    $vence = $sub->fecha_vencimiento;
    notificarMp('987')->assertOk(); // reintento de MP
    expect($sub->fresh()->fecha_vencimiento->equalTo($vence))->toBeTrue();
});

it('un pago aprobado con monto distinto al del pedido no activa nada', function () {
    $pago = iniciarMp(3);
    mpPago($this->mp, '55', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 100.0]);

    notificarMp('55')->assertStatus(422);
    expect($pago->fresh()->estado)->toBe('pendiente')->and($pago->suscripcion->fresh()->estado)->toBe('pendiente');
});

it('comprar un plan pago con otra suscripción paga activa deja una sola activa y plan_activo coincide', function () {
    Http::fake(['*' => Http::response(['success' => true])]);
    $c = Cliente::where('firebase_uid', 'uid-pay')->firstOrFail();
    $vieja = Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', 'hierro')->value('id'), 'estado' => 'activa',
        'ciclo_meses' => 1, 'fecha_inicio' => now(), 'fecha_vencimiento' => now()->addMonth()]);
    $c->update(['plan_activo' => 'hierro']);

    $pago = iniciarMp(1); // oro
    mpPago($this->mp, '830', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1)]);
    notificarMp('830')->assertOk();

    expect($vieja->fresh()->estado)->toBe('reemplazada')
        ->and(Suscripcion::where('cliente_id', $c->id)->where('estado', 'activa')->pluck('id')->all())->toBe([$pago->suscripcion_id])
        ->and($c->fresh()->plan_activo)->toBe('oro')
        ->and($c->fresh()->suscripcionActiva->id)->toBe($pago->suscripcion_id);

    notificarMp('830')->assertOk(); // un reintento de MP no revive ni duplica nada
    expect(Suscripcion::where('cliente_id', $c->id)->where('estado', 'activa')->count())->toBe(1);
});

it('confirmar un pago manual desde el Panel Admin activa la suscripción y reemplaza la prueba', function () {
    Http::fake(['*' => Http::response(['success' => true])]);
    $this->postJson('/api/trial/start', ['plan_nombre' => 'redstone', 'confirma_condiciones' => true], $this->h)->assertCreated();
    $c = Cliente::where('firebase_uid', 'uid-pay')->firstOrFail();
    $sub = Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', 'oro')->value('id'), 'estado' => 'pendiente', 'ciclo_meses' => 1]);

    $hs = tokenFirebase('uid-ceo', config('services.ceo_email'));
    $this->postJson('/api/login', [], $hs)->assertOk();
    $this->postJson('/api/admin/accounting/payment', ['suscripcion_id' => $sub->id, 'monto' => 15, 'medio_pago' => 'transferencia'], $hs)->assertCreated();

    expect($sub->fresh()->estado)->toBe('activa')
        ->and(Suscripcion::whereNotNull('trial_ends_at')->first()->estado)->toBe('reemplazada')
        ->and($c->fresh()->suscripcionActiva->id)->toBe($sub->id);
});

it('el pago asistido deja la suscripción pendiente, abre un ticket y no duplica pedidos', function () {
    $r = $this->postJson('/api/checkout/asistido', ['plan_nombre' => 'oro', 'ciclo_meses' => 3, 'medio' => 'uala'], $this->h)
        ->assertCreated()->assertJson(['monto_usd' => \App\Support\Catalogo::precio('oro', 3), 'medio' => 'Ualá Bis']);
    $this->postJson('/api/checkout/asistido', ['plan_nombre' => 'oro', 'ciclo_meses' => 3, 'medio' => 'uala'], $this->h)
        ->assertCreated()->assertJson(['transaccion_id' => $r->json('transaccion_id')]);

    $pago = Pago::firstOrFail();
    expect(Pago::count())->toBe(1)
        ->and($pago->estado)->toBe('pendiente')->and($pago->pasarela_pago)->toBe('uala')
        ->and($pago->suscripcion->estado)->toBe('pendiente')
        ->and(\App\Models\MensajeTicket::where('mensaje', 'like', '%'.$pago->transaccion_id.'%')->count())->toBe(1);
});

it('el pago asistido valida plan, ciclo y medio', function () {
    $this->postJson('/api/checkout/asistido', ['plan_nombre' => 'oro', 'ciclo_meses' => 3, 'medio' => 'bitcoin'], $this->h)->assertStatus(422);
    $this->postJson('/api/checkout/asistido', ['plan_nombre' => 'inexistente', 'ciclo_meses' => 1, 'medio' => 'uala'], $this->h)->assertStatus(422);
    expect(Pago::count())->toBe(0);
});

it('el Panel Admin confirma un pago asistido una sola vez y activa el plan por su ciclo', function () {
    Http::fake(['*' => Http::response(['success' => true])]);
    $this->postJson('/api/checkout/asistido', ['plan_nombre' => 'oro', 'ciclo_meses' => 6, 'medio' => 'transferencia'], $this->h)->assertCreated();
    $pago = Pago::firstOrFail();

    $this->postJson('/api/admin/accounting/confirm', ['pago_id' => $pago->id, 'medio_pago' => 'transferencia'], $this->h)->assertForbidden();

    $hs = tokenFirebase('uid-ceo', config('services.ceo_email'));
    $this->postJson('/api/login', [], $hs)->assertOk();
    $this->postJson('/api/admin/accounting/confirm', ['pago_id' => $pago->id, 'medio_pago' => 'transferencia'], $hs)->assertOk();
    $this->postJson('/api/admin/accounting/confirm', ['pago_id' => $pago->id, 'medio_pago' => 'transferencia'], $hs)->assertStatus(422);

    $sub = $pago->suscripcion->fresh();
    expect($pago->fresh()->estado)->toBe('completado')->and($sub->estado)->toBe('activa')
        ->and((int) round(now()->diffInMonths($sub->fecha_vencimiento)))->toBe(6);
});

it('Ualá sigue Próximamente: 503 y no crea pedidos', function () {
    $this->postJson('/api/checkout/uala', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => arsDe('oro', (int) 1)], $this->h)->assertStatus(503);
    expect(Pago::count())->toBe(0);
});

it('la tarjeta usa la misma preferencia de Checkout Pro (sin flujo propio) y con PAGOS_ACTIVOS=false da 503', function () {
    $this->postJson('/api/checkout/tarjeta', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => arsDe('oro', (int) 1)], $this->h)
        ->assertOk()->assertJson(['redirect_url' => 'https://sandbox.mp.test/pay']);
    expect(Pago::firstOrFail()->pasarela_pago)->toBe('mercadopago');

    config(['services.pagos_activos' => false]);
    $this->postJson('/api/checkout/tarjeta', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => arsDe('oro', (int) 1)], $this->h)->assertStatus(503);
});

it('al aprobarse el pago se envía el comprobante una sola vez, aunque MP reintente', function () {
    Mail::fake();
    $pago = iniciarMp(3);
    mpPago($this->mp, '555', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 3)]);
    Http::fake(['*' => Http::response(['success' => true])]);

    notificarMp('555')->assertOk();
    notificarMp('555')->assertOk();

    Mail::assertSent(PaymentReceiptMail::class, 1);
    Mail::assertSent(PaymentReceiptMail::class, fn ($m) => $m->hasTo('pay@gmail.com'));
});

it('el comprobante llega en el idioma que eligió la cuenta, aunque el aviso venga del webhook', function () {
    Mail::fake();
    $pago = iniciarMp(3);
    Cliente::where('email', 'pay@gmail.com')->update(['idioma' => 'en']);
    mpPago($this->mp, '556', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 3)]);
    Http::fake(['*' => Http::response(['success' => true])]);

    notificarMp('556')->assertOk();

    Mail::assertSent(PaymentReceiptMail::class, fn ($m) => $m->locale === 'en' && str_starts_with($m->plan, 'Plan ') && str_contains($m->periodo, 'month') && $m->envelope()->subject === 'Payment receipt '.$m->factura.' · Professional Servers');
});

it('un pago rechazado o pendiente en MP no activa nada ni envía comprobante', function (string $estadoMp) {
    Mail::fake();
    $pago = iniciarMp(3);
    mpPago($this->mp, '700', ['status' => $estadoMp, 'external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 3)]);

    notificarMp('700')->assertOk()->assertJson(['status' => 'sin cambios']);

    expect($pago->fresh()->estado)->toBe('pendiente')->and($pago->suscripcion->fresh()->estado)->toBe('pendiente');
    Mail::assertNothingSent();
})->with(['rechazado' => ['rejected'], 'pendiente' => ['pending'], 'en proceso' => ['in_process'], 'cancelado' => ['cancelled']]);

it('una notificación de un pedido desconocido o de moneda distinta no activa nada', function () {
    $pago = iniciarMp(1);
    mpPago($this->mp, '801', ['external_reference' => 'PRO-NOEXISTE', 'transaction_amount' => arsDe('oro', 1)]);
    mpPago($this->mp, '802', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1), 'currency_id' => 'USD']);

    notificarMp('801')->assertOk()->assertJson(['status' => 'sin cambios']);
    notificarMp('802')->assertStatus(422);
    expect($pago->fresh()->estado)->toBe('pendiente');
});

it('live_mode que no coincide con MP_MODO no activa nada ni envía comprobante, y queda en log', function () {
    Mail::fake();
    \Illuminate\Support\Facades\Log::spy();
    $pago = iniciarMp(1);

    // modo prueba + pago real (cuenta vendedora que no es de prueba)
    $this->mp->shouldReceive('cuentaVendedoraEsDePrueba')->andReturn(false);
    mpPago($this->mp, '810', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1), 'live_mode' => true]);
    notificarMp('810')->assertStatus(422);
    // modo prueba + sin dato de live_mode
    mpPago($this->mp, '811', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1), 'live_mode' => null]);
    notificarMp('811')->assertStatus(422);

    expect($pago->fresh()->estado)->toBe('pendiente')->and($pago->suscripcion->fresh()->estado)->toBe('pendiente');
    Mail::assertNothingSent();
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('MP: live_mode no coincide con MP_MODO', \Mockery::type('array'))->twice();

    // modo productivas + pago de prueba
    config(['services.mercadopago.modo' => 'productivas']);
    mpPago($this->mp, '812', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1), 'live_mode' => false]);
    notificarMp('812')->assertStatus(422);
    expect($pago->fresh()->estado)->toBe('pendiente');
});

it('en modo prueba, live_mode=true se acepta solo si la cuenta vendedora es de prueba; productivas no cambia', function (string $modo, bool $live, ?bool $cuentaDePrueba, int $http, string $estado) {
    \Illuminate\Support\Facades\Log::spy();
    $pago = iniciarMp(1);
    config(['services.mercadopago.modo' => $modo]);
    if ($cuentaDePrueba === null) {
        $this->mp->shouldNotReceive('cuentaVendedoraEsDePrueba');
    } else {
        $this->mp->shouldReceive('cuentaVendedoraEsDePrueba')->andReturn($cuentaDePrueba);
    }
    mpPago($this->mp, '820', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1), 'live_mode' => $live]);

    notificarMp('820')->assertStatus($http);
    expect($pago->fresh()->estado)->toBe($estado);
    if ($http === 422) {
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('MP: live_mode no coincide con MP_MODO', \Mockery::type('array'))->once();
    }
})->with([
    'a) prueba + live_mode=true + cuenta de prueba: acepta' => ['prueba', true, true, 200, 'completado'],
    'b) prueba + live_mode=true + cuenta NO de prueba: rechaza' => ['prueba', true, false, 422, 'pendiente'],
    'c) productivas + live_mode=false: sigue rechazando' => ['productivas', false, null, 422, 'pendiente'],
]);

it('con live_mode acorde al modo sí activa (prueba=false, productivas=true)', function () {
    $pago = iniciarMp(1);
    config(['services.mercadopago.modo' => 'productivas']);
    mpPago($this->mp, '813', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1), 'live_mode' => true]);
    notificarMp('813')->assertOk();
    expect($pago->fresh()->estado)->toBe('completado');
});

it('el webhook consulta el pago a MP, no confía en el cuerpo, y guarda cada notificación en la auditoría', function () {
    $audit = $this->mock(AuditLogService::class);
    $pago = iniciarMp(1);
    mpPago($this->mp, '900', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1)]);
    Http::fake(['*' => Http::response(['success' => true])]);
    $resultados = [];
    $audit->shouldReceive('record')->andReturnUsing(function ($evento, $tipo, $id, $srv, $payload) use (&$resultados) {
        expect($evento)->toBe('mercadopago.notificacion');
        $resultados[] = $payload['resultado'];

        return new \App\Models\AuditEvent();
    });

    notificarMp('900')->assertOk();
    notificarMp('900')->assertOk(); // duplicado

    expect($resultados)->toBe(['activado', 'repetido']);
});

it('una notificación de tipo distinto o sin firma se ignora o se rechaza sin tocar el pedido', function () {
    $pago = iniciarMp(1);
    $this->postJson('/api/webhooks/mercadopago', ['type' => 'payment', 'data' => ['id' => '1']])->assertStatus(401);
    expect($pago->fresh()->estado)->toBe('pendiente');
});

/** Pago aprobado por webhook (id de MP 987). */
function pagoAprobado(): Pago
{
    $pago = iniciarMp(1);
    mpPago(test()->mp, '987', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1)]);
    Http::fake(['*' => Http::response(['success' => true])]);
    notificarMp('987')->assertOk();
    expect($pago->fresh()->estado)->toBe('completado');

    return $pago->fresh();
}

it('el reembolso del cliente da de baja la suscripción en el mismo proceso y un webhook repetido no la reactiva', function () {
    $pago = pagoAprobado();
    $sub = $pago->suscripcion;
    expect(Suscripcion::vigentes()->whereKey($sub->id)->exists())->toBeTrue();

    $this->postJson("/api/payments/{$pago->id}/refund", ['motivo_solicitud' => 'ya no lo uso'], $this->h)->assertStatus(202);

    expect($pago->fresh()->estado)->toBe('reembolsado')
        ->and($sub->fresh()->estado)->toBe('reembolsada')
        ->and(Suscripcion::vigentes()->whereKey($sub->id)->exists())->toBeFalse()
        ->and($sub->cliente->fresh()->plan_activo)->toBe('ninguno');

    notificarMp('987')->assertOk(); // MP reenvía "approved"
    expect($pago->fresh()->estado)->toBe('reembolsado')
        ->and($sub->fresh()->estado)->toBe('reembolsada')
        ->and(Suscripcion::vigentes()->whereKey($sub->id)->exists())->toBeFalse();

    // Un segundo pedido de reembolso sobre el mismo pago se rechaza.
    $this->postJson("/api/payments/{$pago->id}/refund", ['motivo_solicitud' => 'otra vez'], $this->h)->assertStatus(422);
});

it('un pago reembolsado o con contracargo sigue así aunque llegue una notificación "approved"', function (string $estado) {
    $pago = pagoAprobado();
    $pago->update(['estado' => $estado]);
    $pago->suscripcion->update(['estado' => 'reembolsada', 'fecha_vencimiento' => now()]);

    notificarMp('987')->assertOk();
    expect($pago->fresh()->estado)->toBe($estado)
        ->and($pago->suscripcion->fresh()->estado)->toBe('reembolsada');
})->with(['reembolsado', 'contracargo']);

it('el reembolso total desde el Panel Admin también da de baja la suscripción y no se repite', function () {
    $pago = pagoAprobado();
    $this->withoutMiddleware(\App\Http\Middleware\FirebaseTokenMiddleware::class);
    $ceo = Cliente::create(['firebase_uid' => 'uid-ceo', 'email' => 'ceo@test.com', 'username' => 'ceo', 'nombre' => 'Ceo', 'password' => 'x', 'role' => 'ceo', 'plan_activo' => 'ninguno']);

    $this->actingAs($ceo)->postJson('/api/admin/accounting/refund', ['pago_id' => $pago->id, 'motivo' => 'devolución total'])->assertCreated();
    expect($pago->suscripcion->fresh()->estado)->toBe('reembolsada');
    $this->actingAs($ceo)->postJson('/api/admin/accounting/refund', ['pago_id' => $pago->id, 'motivo' => 'de nuevo'])->assertStatus(422);
});

it('el reembolso parcial desde el Panel Admin también deja la suscripción reembolsada y fuera de vigentes()', function () {
    $pago = pagoAprobado();
    $sub = $pago->suscripcion;
    $this->withoutMiddleware(\App\Http\Middleware\FirebaseTokenMiddleware::class);
    $ceo = Cliente::create(['firebase_uid' => 'uid-ceo2', 'email' => 'ceo2@test.com', 'username' => 'ceo2', 'nombre' => 'Ceo', 'password' => 'x', 'role' => 'ceo', 'plan_activo' => 'ninguno']);

    $this->actingAs($ceo)->postJson('/api/admin/accounting/refund', ['pago_id' => $pago->id, 'motivo' => 'devolución parcial', 'monto' => 1])->assertCreated();

    expect($pago->fresh()->estado)->toBe('reembolsado')
        ->and($sub->fresh()->estado)->toBe('reembolsada')
        ->and(Suscripcion::vigentes()->whereKey($sub->id)->exists())->toBeFalse()
        ->and(\App\Models\AuditoriaReembolso::where('pago_id', $pago->id)->value('monto_devuelto'))->toEqual(1);
});

/** [freeze, motivo] de cada llamada a /api/admin/freeze. */
function freezesAlDemonio(): array
{
    return Http::recorded(fn ($r) => str_ends_with($r->url(), '/api/admin/freeze'))
        ->map(fn ($p) => [$p[0]['freeze'], $p[0]['motivo'] ?? null])->values()->all();
}

function ceoPagos(): Cliente
{
    test()->withoutMiddleware(\App\Http\Middleware\FirebaseTokenMiddleware::class);

    return Cliente::firstOrCreate(['firebase_uid' => 'uid-ceo-f'], ['email' => 'ceof@test.com', 'username' => 'ceof', 'nombre' => 'Ceo', 'password' => 'x', 'role' => 'ceo', 'plan_activo' => 'ninguno']);
}

it('el reembolso del cliente congela sus servidores (motivo reembolso) y ya no los borra', function () {
    $pago = pagoAprobado();

    $this->postJson("/api/payments/{$pago->id}/refund", ['motivo_solicitud' => 'ya no lo uso'], $this->h)
        ->assertStatus(202)->assertJson(['congelado_pendiente' => false]);

    expect(freezesAlDemonio())->toBe([[true, 'reembolso']])
        ->and($pago->suscripcion->fresh()->congelar_pendiente_desde)->toBeNull();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'destroy-forced'));
});

it('el reembolso total o parcial desde el Panel Admin congela los servidores', function (?float $monto) {
    $pago = pagoAprobado();

    $this->actingAs(ceoPagos())->postJson('/api/admin/accounting/refund', array_filter(['pago_id' => $pago->id, 'motivo' => 'devolución', 'monto' => $monto]))->assertCreated();

    expect(freezesAlDemonio())->toBe([[true, 'reembolso']])
        ->and($pago->suscripcion->fresh()->congelar_pendiente_desde)->toBeNull();
})->with(['total' => [null], 'parcial' => [1.0]]);

it('si el demonio falla al congelar, el reembolso se mantiene y queda pendiente de congelar', function () {
    $pago = pagoAprobado();
    Http::swap(new Illuminate\Http\Client\Factory());
    Http::fake(['*/api/admin/freeze' => Http::response(['success' => false, 'errores' => ['docker caído']], 500), '*' => Http::response(['success' => true])]);

    $this->postJson("/api/payments/{$pago->id}/refund", ['motivo_solicitud' => 'ya no lo uso'], $this->h)
        ->assertStatus(202)->assertJson(['congelado_pendiente' => true]);

    expect($pago->fresh()->estado)->toBe('reembolsado')
        ->and($pago->suscripcion->fresh()->estado)->toBe('reembolsada')
        ->and($pago->suscripcion->fresh()->congelar_pendiente_desde)->not->toBeNull();
});

it('volver a pagar tras un reembolso descongela solo lo congelado por reembolso', function () {
    $pago = pagoAprobado();
    $this->postJson("/api/payments/{$pago->id}/refund", ['motivo_solicitud' => 'ya no lo uso'], $this->h)->assertStatus(202);

    $nuevo = iniciarMp(1);
    mpPago($this->mp, '988', ['external_reference' => $nuevo->transaccion_id, 'transaction_amount' => arsDe('oro', 1)]);
    notificarMp('988')->assertOk();

    expect($nuevo->suscripcion->fresh()->estado)->toBe('activa')
        ->and(freezesAlDemonio())->toBe([[true, 'reembolso'], [false, 'reembolso']]); // el demonio libera solo motivo=reembolso
});

it('una cuenta congelada a mano por el staff sigue congelada aunque vuelva a pagar tras un reembolso', function () {
    $pago = pagoAprobado();
    $this->postJson("/api/payments/{$pago->id}/refund", ['motivo_solicitud' => 'ya no lo uso'], $this->h)->assertStatus(202);
    $nuevo = iniciarMp(1);
    Cliente::where('firebase_uid', 'uid-pay')->update(['estado' => 'congelado']); // Zona de Hielo antes de que MP confirme
    mpPago($this->mp, '988', ['external_reference' => $nuevo->transaccion_id, 'transaction_amount' => arsDe('oro', 1)]);
    notificarMp('988')->assertOk();

    expect($nuevo->suscripcion->fresh()->estado)->toBe('activa')
        ->and(freezesAlDemonio())->toBe([[true, 'reembolso']]); // ningún descongelado
});

it('si falla el descongelado al volver a pagar, queda marcado para que el scheduler lo reintente', function () {
    $pago = pagoAprobado();
    $this->postJson("/api/payments/{$pago->id}/refund", ['motivo_solicitud' => 'ya no lo uso'], $this->h)->assertStatus(202);
    $nuevo = iniciarMp(1);
    Http::swap(new Illuminate\Http\Client\Factory());
    Http::fake(['*/api/admin/freeze' => Http::response(['success' => false], 500), '*' => Http::response(['success' => true])]);

    mpPago($this->mp, '988', ['external_reference' => $nuevo->transaccion_id, 'transaction_amount' => arsDe('oro', 1)]);
    notificarMp('988')->assertOk();

    expect($nuevo->suscripcion->fresh()->estado)->toBe('activa')
        ->and($pago->suscripcion->fresh()->descongelar_pendiente_desde)->not->toBeNull();

    Http::swap(new Illuminate\Http\Client\Factory());
    Http::fake(['*' => Http::response(['success' => true, 'afectados' => 1, 'errores' => []])]);
    $this->artisan('suscripciones:vencer')->assertSuccessful();
    expect($pago->suscripcion->fresh()->descongelar_pendiente_desde)->toBeNull();
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/admin/freeze') && $r['freeze'] === false && $r['motivo'] === 'reembolso');
});

// ---------- Comprobante: USD, total en ARS y tipo de cambio ----------

it('el comprobante del plan muestra el precio en USD, el total en ARS y la tasa guardada al crear el pago, sin texto de créditos', function () {
    Mail::fake();
    $pago = iniciarMp(3);
    expect((float) $pago->tasa_ars)->toBe(1000.0); // la tasa (MP_TASA_ARS) queda guardada en el pago
    mpPago($this->mp, '557', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 3)]);
    Http::fake(['*' => Http::response(['success' => true])]);

    notificarMp('557')->assertOk();

    $pago->refresh();
    Mail::assertSent(PaymentReceiptMail::class, 1);
    Mail::assertSent(PaymentReceiptMail::class, function (PaymentReceiptMail $m) use ($pago) {
        $html = $m->render();

        return ! $m->creditos
            && $m->factura === '#PS-'.str_pad((string) $pago->id, 6, '0', STR_PAD_LEFT)
            && $m->precio === '$'.number_format((float) $pago->monto, 2, '.', '').' USD'
            && $m->precioArs === 'ARS '.number_format((float) $pago->monto_ars, 2, ',', '.')
            && $m->tasaArs === '1.000,00'
            && $m->fechaTasa === $pago->created_at->timezone('America/Argentina/Buenos_Aires')->format('d/m/Y')
            && str_contains($html, 'Alojamiento para servidores de Minecraft') && str_contains($html, '📦 Tu plan incluye (activo):')
            && str_contains($html, 'TOTAL EN ARS') && str_contains($html, 'Tipo de cambio aplicado: 1 USD = 1.000,00 ARS ('.$m->fechaTasa.')')
            && ! str_contains($html, 'Créditos extra') && ! str_contains($html, 'Tu compra incluye');
    });
});

it('un pago sin tasa guardada muestra el total en ARS sin inventar el tipo de cambio', function () {
    Mail::fake();
    $pago = iniciarMp(3);
    $pago->update(['tasa_ars' => null]); // pedido anterior a la columna
    mpPago($this->mp, '558', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 3)]);
    Http::fake(['*' => Http::response(['success' => true])]);

    notificarMp('558')->assertOk();

    Mail::assertSent(PaymentReceiptMail::class, function (PaymentReceiptMail $m) {
        $html = $m->render();

        return $m->precioArs !== null && $m->tasaArs === null && str_contains($html, 'TOTAL EN ARS') && ! str_contains($html, 'Tipo de cambio');
    });
});

it('si el correo del comprobante falla, el plan queda activado, el error se registra y no se reintenta', function () {
    $pago = iniciarMp(3);
    mpPago($this->mp, '559', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 3)]);
    Http::fake(['*' => Http::response(['success' => true])]);
    Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('smtp caído'));
    \Illuminate\Support\Facades\Log::spy();

    notificarMp('559')->assertOk();
    notificarMp('559')->assertOk(); // el aviso repetido no vuelve a intentar el correo (Mail::to una sola vez)

    expect($pago->fresh()->estado)->toBe('completado')->and($pago->suscripcion->fresh()->estado)->toBe('activa');
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
        ->with('No se pudo enviar el comprobante de pago', Mockery::on(fn ($c) => $c['pago'] === $pago->id && $c['error'] === 'smtp caído'))->once();
});

// ---------- Aviso de venta a Discord (webhook simulado) ----------

const WEBHOOK_VENTAS = 'https://discord.test/api/webhooks/123/secreto-del-webhook';

it('al confirmarse un plan se avisa la venta a Discord una sola vez, con compra, cuenta, montos y vencimiento', function () {
    config(['services.discord.ventas_webhook' => WEBHOOK_VENTAS]);
    Mail::fake();
    $pago = iniciarMp(3);
    mpPago($this->mp, '560', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 3)]);
    Http::fake(['discord.test/*' => Http::response(null, 204), '*' => Http::response(['success' => true])]);

    notificarMp('560')->assertOk();
    notificarMp('560')->assertOk(); // aviso repetido de MP: no se vuelve a avisar

    $pago->refresh();
    $avisos = Http::recorded(fn ($r) => str_starts_with($r->url(), 'https://discord.test/'))->values();
    expect($avisos)->toHaveCount(1);
    $texto = $avisos[0][0]['content'];
    $vence = \App\Support\Idioma::con('es', fn () => \App\Support\CorreoFormato::fecha($pago->suscripcion->fecha_vencimiento));
    expect($texto)->toContain('Nueva venta** · Plan')->toContain('Plan Oro · 3 meses')
        ->toContain('PS-'.str_pad((string) $pago->suscripcion->cliente_id, 6, '0', STR_PAD_LEFT))
        ->toContain('US$ '.number_format((float) $pago->monto, 2, '.', ''))->toContain('ARS '.number_format((float) $pago->monto_ars, 2, ',', '.'))
        ->toContain('**Vence:** '.$vence)->toContain('#PS-'.str_pad((string) $pago->id, 6, '0', STR_PAD_LEFT))
        ->and($avisos[0][0]['allowed_mentions'])->toBe(['parse' => []]);
});

it('sin webhook configurado no se avisa nada y el pago se activa igual', function () {
    config(['services.discord.ventas_webhook' => null]);
    Mail::fake();
    $pago = iniciarMp(3);
    mpPago($this->mp, '561', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 3)]);
    Http::fake(['*' => Http::response(['success' => true])]);

    notificarMp('561')->assertOk();

    expect($pago->fresh()->estado)->toBe('completado')
        ->and(Http::recorded(fn ($r) => str_contains($r->url(), 'discord')))->toHaveCount(0);
});

it('si Discord falla el pago queda activado, se registra el error sin la URL secreta y no se reintenta', function (string $modo) {
    config(['services.discord.ventas_webhook' => WEBHOOK_VENTAS]);
    Mail::fake();
    \Illuminate\Support\Facades\Log::spy();
    $pago = iniciarMp(3);
    mpPago($this->mp, '562', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => arsDe('oro', 3)]);
    Http::fake([
        'discord.test/*' => $modo === 'caido'
            ? fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 7: Failed to connect for '.WEBHOOK_VENTAS)
            : Http::response(['message' => 'Unknown Webhook'], 404),
        '*' => Http::response(['success' => true]),
    ]);

    notificarMp('562')->assertOk();
    notificarMp('562')->assertOk();

    expect($pago->fresh()->estado)->toBe('completado')->and($pago->suscripcion->fresh()->estado)->toBe('activa')
        // un pedido que tira excepción de conexión no queda en recorded(): ahí el único intento lo prueba el log (una sola vez)
        ->and(Http::recorded(fn ($r) => str_starts_with($r->url(), 'https://discord.test/')))->toHaveCount($modo === 'caido' ? 0 : 1);
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('No se pudo enviar el aviso de venta a Discord',
        Mockery::on(fn ($c) => $c['pago'] === $pago->id && ! str_contains(json_encode($c), 'secreto-del-webhook')))->once();
})->with(['caido', 'rechazado']);
