<?php

use App\Models\Pago;
use App\Models\Suscripcion;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->resultados = [];
    $this->mock(AuditLogService::class)->shouldReceive('record')->andReturnUsing(function ($evento, $tipo, $id, $srv, $payload) {
        $this->resultados[] = [$evento, $id, $payload['origen'] ?? null, $payload['resultado'] ?? null];

        return new \App\Models\AuditEvent();
    })->byDefault();
    config(['app.url' => 'https://proservers.test', 'services.daemon.secret' => 's']);
    $this->mp = fakeMp(); // modo prueba, tasa 1000, SDK reemplazado: nada sale a la red
    $this->mp->shouldReceive('obtenerPago')->andReturn(null)->byDefault(); // id que MP no conoce
    $this->h = tokenFirebase('uid-ipn', 'ipn@gmail.com');
    $this->postJson('/api/login', [], $this->h)->assertOk();

    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => arsDe('oro', 1)], $this->h)->assertOk();
    $this->pago = Pago::latest('id')->firstOrFail();
    Http::fake(['*' => Http::response(['success' => true])]);
});

/** Aviso IPN viejo: sin firma, solo topic e id en la URL (y un cuerpo que no debe creerse). */
function avisoIpn(string $id, array $cuerpo = [])
{
    return test()->postJson("/api/webhooks/mercadopago?topic=payment&id={$id}", $cuerpo);
}

function avisoFirmado(string $id, string $secret = 'mp-secret')
{
    $ts = '1700000000';
    $firma = hash_hmac('sha256', "id:{$id};request-id:req-1;ts:{$ts};", $secret);

    return test()->postJson('/api/webhooks/mercadopago', ['type' => 'payment', 'data' => ['id' => $id]], ['x-signature' => "ts={$ts},v1={$firma}", 'x-request-id' => 'req-1']);
}

function sinCambios(): void
{
    expect(test()->pago->fresh()->estado)->toBe('pendiente')
        ->and(test()->pago->suscripcion->fresh()->estado)->toBe('pendiente')
        ->and(Suscripcion::where('estado', 'activa')->count())->toBe(0);
}

it('merchant_order sin firma responde 200, no consulta a MP, no toca la base ni audita', function () {
    $this->mp->shouldNotReceive('obtenerPago');
    $this->postJson('/api/webhooks/mercadopago?id=46960365674&topic=merchant_order')->assertOk()->assertJson(['status' => 'ignorado']);
    $this->postJson('/api/webhooks/mercadopago', ['type' => 'merchant_order', 'data' => ['id' => '1']])->assertOk();

    sinCambios();
    expect($this->resultados)->toBe([]);
});

it('merchant_order con el id de un pago aprobado real tampoco activa nada', function () {
    $this->mp->shouldNotReceive('obtenerPago'); // ni siquiera se consulta: el id podría ser el de un pago aprobado real
    $this->postJson('/api/webhooks/mercadopago?id=500&topic=merchant_order')->assertOk();
    $this->postJson('/api/webhooks/mercadopago?topic=merchant_order', ['type' => 'payment', 'data' => ['id' => '500']])->assertStatus(401);

    sinCambios();
});

it('el aviso de pago firmado sigue exigiendo firma: sin firma o con firma inválida da 401', function () {
    $this->postJson('/api/webhooks/mercadopago', ['type' => 'payment', 'data' => ['id' => '123']])->assertStatus(401);
    avisoFirmado('123', 'otro-secret')->assertStatus(401);

    sinCambios();
    expect($this->resultados)->toBe([]);
});

it('el aviso firmado válido sigue activando, con origen firmado en la auditoría', function () {
    mpPago($this->mp, '600', ['external_reference' => $this->pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1)]);
    avisoFirmado('600')->assertOk();

    expect($this->pago->fresh()->estado)->toBe('completado')
        ->and($this->resultados)->toBe([['mercadopago.notificacion', '600', 'firmado', 'activado']]);
});

it('IPN topic=payment con id inexistente en MP no activa nada', function () {
    avisoIpn('404404')->assertOk()->assertJson(['status' => 'sin cambios']);

    sinCambios();
    expect($this->resultados)->toBe([['mercadopago.notificacion', '404404', 'ipn', 'pago_inexistente']]);
});

it('IPN con un pago de MP por un monto distinto no activa nada', function () {
    mpPago($this->mp, '700', ['external_reference' => $this->pago->transaccion_id, 'transaction_amount' => 100.0]);
    avisoIpn('700')->assertStatus(422);

    sinCambios();
    expect($this->resultados[0][3])->toBe('monto_no_coincide');
});

it('IPN con un pago de MP de una referencia ajena no activa nada', function () {
    mpPago($this->mp, '701', ['external_reference' => 'PRO-AJENA0000000000', 'transaction_amount' => arsDe('oro', 1)]);
    avisoIpn('701')->assertOk();

    sinCambios();
    expect($this->resultados[0][3])->toBe('pedido_desconocido');
});

it('IPN con un pago de MP de otro modo (live_mode) no activa nada', function () {
    mpPago($this->mp, '702', ['external_reference' => $this->pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1), 'live_mode' => true]);
    $this->mp->shouldReceive('cuentaVendedoraEsDePrueba')->andReturn(false);
    avisoIpn('702')->assertStatus(422);

    sinCambios();
    expect($this->resultados[0][3])->toBe('live_mode_no_coincide');
});

it('IPN con un pago de MP rechazado no activa nada', function () {
    mpPago($this->mp, '703', ['external_reference' => $this->pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1), 'status' => 'rejected']);
    avisoIpn('703')->assertOk();

    sinCambios();
    expect($this->resultados[0][3])->toBe('sin_aprobar');
});

it('IPN no cree nada del aviso: un cuerpo que dice "aprobado" no cambia lo que responde MP', function () {
    mpPago($this->mp, '704', ['external_reference' => $this->pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1), 'status' => 'pending']);
    avisoIpn('704', ['status' => 'approved', 'external_reference' => $this->pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1), 'live_mode' => false])->assertOk();

    sinCambios();
});

it('IPN de un pago aprobado y correcto activa una sola vez; el repetido queda "repetido"', function () {
    mpPago($this->mp, '800', ['external_reference' => $this->pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1)]);
    avisoIpn('800')->assertOk();
    $vence = $this->pago->suscripcion->fresh()->fecha_vencimiento;
    avisoIpn('800')->assertOk();

    expect($this->pago->fresh()->estado)->toBe('completado')
        ->and($this->pago->suscripcion->fresh()->estado)->toBe('activa')
        ->and($this->pago->suscripcion->fresh()->fecha_vencimiento->equalTo($vence))->toBeTrue()
        ->and(array_column($this->resultados, 3))->toBe(['activado', 'repetido'])
        ->and(array_column($this->resultados, 2))->toBe(['ipn', 'ipn']);
});

it('IPN con un id que no es numérico va por la firma y da 401', function () {
    $this->postJson('/api/webhooks/mercadopago?topic=payment&id=abc')->assertStatus(401);
    $this->postJson('/api/webhooks/mercadopago?topic=payment&id=1', ['data' => ['id' => '1']])->assertStatus(401); // con data.id es el flujo firmado

    sinCambios();
});

/** Firma un aviso con el texto que se le pase, como lo haría MP. */
function firmaMp(string $manifiesto, string $ts = '1700000000', string $secret = 'mp-secret'): string
{
    return "ts={$ts},v1=".hash_hmac('sha256', $manifiesto, $secret);
}

it('firma sin x-request-id: el texto firmado omite request-id y el aviso se acepta', function () {
    mpPago($this->mp, '610', ['external_reference' => $this->pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1)]);
    $this->postJson('/api/webhooks/mercadopago', ['type' => 'payment', 'data' => ['id' => '610']], ['x-signature' => firmaMp('id:610;ts:1700000000;')])
        ->assertOk();

    expect($this->pago->fresh()->estado)->toBe('completado')
        ->and($this->resultados)->toBe([['mercadopago.notificacion', '610', 'firmado', 'activado']]);
});

it('sin x-request-id ya no vale la firma con "request-id:;" vacío', function () {
    $this->postJson('/api/webhooks/mercadopago', ['type' => 'payment', 'data' => ['id' => '611']], ['x-signature' => firmaMp('id:611;request-id:;ts:1700000000;')])
        ->assertStatus(401);

    sinCambios();
});

it('id distinto en la URL y en el cuerpo: vale el de la URL, para la firma y para el pago', function () {
    mpPago($this->mp, '620', ['external_reference' => $this->pago->transaccion_id, 'transaction_amount' => arsDe('oro', 1)]);
    $h = ['x-signature' => firmaMp('id:620;request-id:req-9;ts:1700000000;'), 'x-request-id' => 'req-9'];
    $this->postJson('/api/webhooks/mercadopago?data.id=620&type=payment', ['type' => 'payment', 'data' => ['id' => '999']], $h)->assertOk();

    expect($this->pago->fresh()->estado)->toBe('completado')
        ->and($this->resultados)->toBe([['mercadopago.notificacion', '620', 'firmado', 'activado']]);
});

it('id distinto en la URL y en el cuerpo: firmar con el id del cuerpo da 401', function () {
    $h = ['x-signature' => firmaMp('id:999;request-id:req-9;ts:1700000000;'), 'x-request-id' => 'req-9'];
    $this->postJson('/api/webhooks/mercadopago?data.id=620&type=payment', ['type' => 'payment', 'data' => ['id' => '999']], $h)->assertStatus(401);

    sinCambios();
});

it('el registro de firma inválida dice qué llegó y de dónde salió el id, sin clave ni firma', function () {
    $logs = [];
    \Illuminate\Support\Facades\Log::listen(function ($e) use (&$logs) { $logs[] = [$e->message, $e->context]; });
    $firmaSinReq = firmaMp('id:630;ts:1700000000;');
    $this->postJson('/api/webhooks/mercadopago?data.id=630', ['type' => 'payment'], ['x-signature' => $firmaSinReq, 'x-request-id' => 'req-x'])->assertStatus(401);
    $this->postJson('/api/webhooks/mercadopago', ['type' => 'test', 'data' => ['id' => '123456']])->assertStatus(401);

    $ctx = array_values(array_filter($logs, fn ($l) => $l[0] === 'MP: notificación con firma inválida'));
    expect($ctx)->toHaveCount(2)
        ->and($ctx[0][1])->toMatchArray(['ts' => true, 'v1' => true, 'x_request_id' => true, 'id_desde' => 'url', 'coincidiria_sin_request_id' => true])
        ->and($ctx[1][1])->toMatchArray(['ts' => false, 'v1' => false, 'x_request_id' => false, 'id_desde' => 'cuerpo', 'coincidiria_sin_request_id' => null]);
    $texto = json_encode($ctx);
    expect($texto)->not->toContain('mp-secret')->not->toContain(explode('v1=', $firmaSinReq)[1])->not->toContain('req-x');
});
