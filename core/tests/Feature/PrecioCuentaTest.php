<?php

use App\Models\Cliente;
use App\Models\Pago;
use App\Services\AuditLogService;
use App\Support\Catalogo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->mock(AuditLogService::class)->shouldReceive('record')->andReturn(new \App\Models\AuditEvent())->byDefault();
    config(['app.url' => 'https://proservers.test', 'services.daemon.secret' => 's']);
    $this->mp = fakeMp(); // tasa de prueba: 1000 ARS por USD

    // Otra cuenta, logueada primero para que tenga su fila.
    $this->hOtra = tokenFirebase('uid-otra', 'otra@gmail.com');
    $this->postJson('/api/login', [], $this->hOtra)->assertOk();
    $this->otra = Cliente::where('firebase_uid', 'uid-otra')->firstOrFail();

    // La cuenta con precio especial.
    $this->h = tokenFirebase('uid-especial', 'especial@gmail.com');
    $this->postJson('/api/login', [], $this->h)->assertOk();
    $this->cliente = Cliente::where('firebase_uid', 'uid-especial')->firstOrFail();

    config(['precios_cuenta' => [$this->cliente->id => ['redstone' => [1 => 11.00]]]]);
});

it('el config publicado solo tiene precios positivos de planes y ciclos que se venden (vacío también vale)', function () {
    $publicado = require base_path('config/precios_cuenta.php');
    expect($publicado)->toBeArray();
    foreach ($publicado as $clienteId => $planes) {
        expect($clienteId)->toBeInt()->toBeGreaterThan(0);
        foreach ($planes as $plan => $ciclos) {
            foreach ($ciclos as $ciclo => $usd) {
                expect(Catalogo::precio((string) $plan, (int) $ciclo))->not->toBeNull()->and((float) $usd)->toBeGreaterThan(0.0);
            }
        }
    }
});

it('la cuenta con precio especial cotiza Redstone 1 mes a 11 USD; otra cuenta ve el precio público', function () {
    $this->getJson('/api/checkout/cotizacion?plan_nombre=redstone&ciclo_meses=1', $this->h)->assertOk()
        ->assertJson(['monto_usd' => 11.0, 'monto_ars' => 11000.0]);

    tokenFirebase('uid-otra', 'otra@gmail.com');
    $publico = Catalogo::precio('redstone', 1);
    expect($publico)->not->toBe(11.0);
    $this->getJson('/api/checkout/cotizacion?plan_nombre=redstone&ciclo_meses=1', $this->hOtra)->assertOk()
        ->assertJson(['monto_usd' => $publico]);
});

it('con otro ciclo la misma cuenta paga el precio normal', function () {
    $this->getJson('/api/checkout/cotizacion?plan_nombre=redstone&ciclo_meses=3', $this->h)->assertOk()
        ->assertJson(['monto_usd' => Catalogo::precio('redstone', 3)]);
});

it('el endpoint de precios de cuenta devuelve el especial solo a esa cuenta y vacío al resto', function () {
    $this->getJson('/api/checkout/precios-cuenta', $this->h)->assertOk()
        ->assertExactJson(['success' => true, 'precios' => ['redstone' => ['1' => ['usd' => 11, 'ars' => 11000]]]]);

    tokenFirebase('uid-otra', 'otra@gmail.com');
    $this->getJson('/api/checkout/precios-cuenta', $this->hOtra)->assertOk()->assertExactJson(['success' => true, 'precios' => []]);

    $this->getJson('/api/checkout/precios-cuenta')->assertUnauthorized();
});

it('el precio público (/api/plans) no cambia', function () {
    $r = $this->getJson('/api/plans')->assertOk()->json('planes');
    $redstone = collect($r)->firstWhere('nombre', 'redstone');
    expect((float) $redstone['precios'][1])->toBe(Catalogo::precio('redstone', 1));
});

it('si el monto en pesos que vio la cuenta no es el del precio especial, responde 409 y no crea nada', function () {
    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'redstone', 'ciclo_meses' => 1, 'monto_ars' => arsDe('redstone', 1)], $this->h)
        ->assertStatus(409)->assertJson(['monto_ars' => 11000.0]);
    expect(Pago::count())->toBe(0);
});

it('el pago a 11 USD crea la preferencia por 11, guarda 11000 ARS y el webhook lo activa', function () {
    $this->mp->shouldReceive('crearPreferencia')->once()
        ->withArgs(fn ($plan, $ciclo, $monto) => $plan->nombre === 'redstone' && $ciclo === 1 && $monto === 11.0)
        ->andReturn('https://sandbox.mp.test/pay');
    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'redstone', 'ciclo_meses' => 1, 'monto_ars' => 11000.0], $this->h)->assertOk();

    $pago = Pago::latest('id')->firstOrFail();
    expect((float) $pago->monto)->toBe(11.0)->and((float) $pago->monto_ars)->toBe(11000.0);

    mpPago($this->mp, '777', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 11000.0]);
    Http::fake(['*' => Http::response(['success' => true])]);
    $ts = '1700000000';
    $firma = hash_hmac('sha256', "id:777;request-id:req-1;ts:{$ts};", 'mp-secret');
    $this->postJson('/api/webhooks/mercadopago', ['type' => 'payment', 'data' => ['id' => '777']], ['x-signature' => "ts={$ts},v1={$firma}", 'x-request-id' => 'req-1'])
        ->assertOk();

    expect($pago->fresh()->estado)->toBe('completado')->and($pago->suscripcion->fresh()->estado)->toBe('activa');
});

it('el pago asistido de esa cuenta también usa el precio especial', function () {
    $this->postJson('/api/checkout/asistido', ['plan_nombre' => 'redstone', 'ciclo_meses' => 1, 'medio' => array_key_first(\App\Http\Controllers\CheckoutController::ASISTIDOS)], $this->h)
        ->assertSuccessful();
    expect((float) Pago::latest('id')->firstOrFail()->monto)->toBe(11.0);
});

it('vaciar el config vuelve al precio público para esa cuenta', function () {
    config(['precios_cuenta' => []]);
    $this->getJson('/api/checkout/cotizacion?plan_nombre=redstone&ciclo_meses=1', $this->h)->assertOk()
        ->assertJson(['monto_usd' => Catalogo::precio('redstone', 1)]);
    $this->getJson('/api/checkout/precios-cuenta', $this->h)->assertOk()->assertExactJson(['success' => true, 'precios' => []]);
});
