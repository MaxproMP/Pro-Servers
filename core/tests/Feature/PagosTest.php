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
    test()->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => $ciclo], test()->h)
        ->assertOk()->assertJson(['redirect_url' => 'https://sandbox.mp.test/pay']);

    return Pago::latest('id')->firstOrFail();
}

it('Mercado Pago y tarjetas (dentro de Checkout Pro) quedan habilitados; Google Pay y Ualá siguen Próximamente', function () {
    $this->getJson('/api/checkout/pasarelas', $this->h)->assertOk()
        ->assertJson(['pasarelas' => ['mercadopago' => true, 'tarjeta' => true, 'googlepay' => false, 'uala' => false], 'tasa_ars' => 1000]);
});

it('con PAGOS_ACTIVOS=false el checkout responde 503, no crea nada y el botón queda en Próximamente', function () {
    config(['services.pagos_activos' => false]);
    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('pasarelas.mercadopago', false);
    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 1], $this->h)->assertStatus(503);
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

    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 1], $this->h)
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

    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 1], $this->h)->assertStatus(500);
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

it('una pasarela sin integración no crea pagos huérfanos', function () {
    $this->postJson('/api/checkout/uala', ['plan_nombre' => 'oro', 'ciclo_meses' => 1], $this->h)->assertStatus(503);
    expect(Pago::count())->toBe(0);
});

it('solo acepta los ciclos con descuento publicados', function () {
    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 2], $this->h)->assertStatus(422);
});

it('el pedido se calcula en servidor y se manda la referencia al SDK', function () {
    $this->mp->shouldReceive('crearPreferencia')->once()
        ->withArgs(fn ($plan, $ciclo, $monto, $ref, $email) => $plan->nombre === 'oro' && $ciclo === 3 && $monto === 40.5 && str_starts_with($ref, 'PRO-') && $email === 'pay@gmail.com')
        ->andReturn('https://sandbox.mp.test/pay');
    $pago = iniciarMp(3);

    expect((float) $pago->monto)->toBe(40.5)->and($pago->estado)->toBe('pendiente')->and($pago->pasarela_pago)->toBe('mercadopago');
});

it('si MP falla, el pago queda fallido y la suscripción cancelada', function () {
    $this->mp->shouldReceive('crearPreferencia')->andThrow(new \RuntimeException('MP caído'));
    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 1], $this->h)->assertStatus(502);

    expect(Pago::firstOrFail()->estado)->toBe('fallido')->and(Suscripcion::firstOrFail()->estado)->toBe('cancelada');
});

it('el webhook de MP rechaza firmas inválidas', function () {
    $pago = iniciarMp();
    notificarMp('123', 'otro-secret')->assertStatus(401);
    expect($pago->fresh()->estado)->toBe('pendiente');
});

it('un pago aprobado en MP activa la suscripción por su ciclo, una sola vez', function () {
    $pago = iniciarMp(3);
    mpPago($this->mp, '987', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 40500.0]);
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

it('confirmar un pago manual desde el Panel Admin activa la suscripción y reemplaza la prueba', function () {
    Http::fake(['*' => Http::response(['success' => true])]);
    $this->postJson('/api/trial/start', ['plan_nombre' => 'redstone'], $this->h)->assertCreated();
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
        ->assertCreated()->assertJson(['monto_usd' => 40.5, 'medio' => 'Ualá Bis']);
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

it('Google Pay y Ualá siguen Próximamente: 503 y no crean pedidos', function () {
    foreach (['googlepay', 'uala'] as $medio) {
        $this->postJson("/api/checkout/{$medio}", ['plan_nombre' => 'oro', 'ciclo_meses' => 1], $this->h)->assertStatus(503);
    }
    expect(Pago::count())->toBe(0);
});

it('la tarjeta usa la misma preferencia de Checkout Pro (sin flujo propio) y con PAGOS_ACTIVOS=false da 503', function () {
    $this->postJson('/api/checkout/tarjeta', ['plan_nombre' => 'oro', 'ciclo_meses' => 1], $this->h)
        ->assertOk()->assertJson(['redirect_url' => 'https://sandbox.mp.test/pay']);
    expect(Pago::firstOrFail()->pasarela_pago)->toBe('mercadopago');

    config(['services.pagos_activos' => false]);
    $this->postJson('/api/checkout/tarjeta', ['plan_nombre' => 'oro', 'ciclo_meses' => 1], $this->h)->assertStatus(503);
});

it('Google Pay queda asistido (sin pasarela nativa) y se registra con medio tarjeta', function () {
    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('pasarelas.googlepay', false)->assertJsonPath('pasarelas.tarjeta', true);
    $this->postJson('/api/checkout/googlepay', ['plan_nombre' => 'oro', 'ciclo_meses' => 1], $this->h)->assertStatus(503);

    $this->postJson('/api/checkout/asistido', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'medio' => 'googlepay'], $this->h)
        ->assertCreated()->assertJsonPath('medio', 'Google Pay');
    expect(Pago::latest('id')->first()->medio_pago)->toBe('tarjeta');
});

it('al aprobarse el pago se envía el comprobante una sola vez, aunque MP reintente', function () {
    Mail::fake();
    $pago = iniciarMp(3);
    mpPago($this->mp, '555', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 40500.0]);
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
    mpPago($this->mp, '556', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 40500.0]);
    Http::fake(['*' => Http::response(['success' => true])]);

    notificarMp('556')->assertOk();

    Mail::assertSent(PaymentReceiptMail::class, fn ($m) => $m->locale === 'en' && str_starts_with($m->plan, 'Plan ') && str_contains($m->periodo, 'month') && $m->envelope()->subject === 'Payment receipt '.$m->factura.' · Professional Servers');
});

it('un pago rechazado o pendiente en MP no activa nada ni envía comprobante', function (string $estadoMp) {
    Mail::fake();
    $pago = iniciarMp(3);
    mpPago($this->mp, '700', ['status' => $estadoMp, 'external_reference' => $pago->transaccion_id, 'transaction_amount' => 40500.0]);

    notificarMp('700')->assertOk()->assertJson(['status' => 'sin cambios']);

    expect($pago->fresh()->estado)->toBe('pendiente')->and($pago->suscripcion->fresh()->estado)->toBe('pendiente');
    Mail::assertNothingSent();
})->with(['rechazado' => ['rejected'], 'pendiente' => ['pending'], 'en proceso' => ['in_process'], 'cancelado' => ['cancelled']]);

it('una notificación de un pedido desconocido o de moneda distinta no activa nada', function () {
    $pago = iniciarMp(1);
    mpPago($this->mp, '801', ['external_reference' => 'PRO-NOEXISTE', 'transaction_amount' => 15000.0]);
    mpPago($this->mp, '802', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 15000.0, 'currency_id' => 'USD']);

    notificarMp('801')->assertOk()->assertJson(['status' => 'sin cambios']);
    notificarMp('802')->assertStatus(422);
    expect($pago->fresh()->estado)->toBe('pendiente');
});

it('live_mode que no coincide con MP_MODO no activa nada ni envía comprobante, y queda en log', function () {
    Mail::fake();
    \Illuminate\Support\Facades\Log::spy();
    $pago = iniciarMp(1);

    // modo prueba + pago real
    mpPago($this->mp, '810', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 15000.0, 'live_mode' => true]);
    notificarMp('810')->assertStatus(422);
    // modo prueba + sin dato de live_mode
    mpPago($this->mp, '811', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 15000.0, 'live_mode' => null]);
    notificarMp('811')->assertStatus(422);

    expect($pago->fresh()->estado)->toBe('pendiente')->and($pago->suscripcion->fresh()->estado)->toBe('pendiente');
    Mail::assertNothingSent();
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('MP: live_mode no coincide con MP_MODO', \Mockery::type('array'))->twice();

    // modo productivas + pago de prueba
    config(['services.mercadopago.modo' => 'productivas']);
    mpPago($this->mp, '812', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 15000.0, 'live_mode' => false]);
    notificarMp('812')->assertStatus(422);
    expect($pago->fresh()->estado)->toBe('pendiente');
});

it('con live_mode acorde al modo sí activa (prueba=false, productivas=true)', function () {
    $pago = iniciarMp(1);
    config(['services.mercadopago.modo' => 'productivas']);
    mpPago($this->mp, '813', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 15000.0, 'live_mode' => true]);
    notificarMp('813')->assertOk();
    expect($pago->fresh()->estado)->toBe('completado');
});

it('el webhook consulta el pago a MP, no confía en el cuerpo, y guarda cada notificación en la auditoría', function () {
    $audit = $this->mock(AuditLogService::class);
    $pago = iniciarMp(1);
    mpPago($this->mp, '900', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 15000.0]);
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
