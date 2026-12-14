<?php

use App\Models\Pago;
use App\Models\Suscripcion;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->mock(AuditLogService::class)->shouldReceive('record')->andReturn(new \App\Models\AuditEvent())->byDefault();
    config(['app.url' => 'https://proservers.test', 'services.daemon.secret' => 's', 'services.daemon.url' => 'http://node.test']);
    $this->mp = fakeMp();
    $this->h = tokenFirebase('uid-cap', 'cap@gmail.com');
    $this->postJson('/api/login', [], $this->h)->assertOk();
});

function pagarHierro()
{
    return test()->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'hierro', 'ciclo_meses' => 1, 'monto_ars' => arsDe('hierro', 1)], test()->h);
}

it('si Node dice que el plan no entra, 409 sin_capacidad y no se crea cobro, suscripción ni preferencia', function () {
    Http::fake(['node.test/api/capacidad*' => Http::response(['success' => true, 'entra' => false])]);
    $this->mp->shouldNotReceive('crearPreferencia');

    pagarHierro()->assertStatus(409)->assertJson(['codigo' => 'sin_capacidad'])
        ->assertJsonPath('error', fn (string $e) => str_contains($e, 'Hierro') && str_contains($e, 'No se te cobró nada'));

    expect(Pago::count())->toBe(0)->and(Suscripcion::count())->toBe(0);
    // Laravel firma con el secreto compartido y manda la RAM y la CPU de la tabla planes y el uid del cliente (sus servidores se reemplazan)
    $plan = \App\Models\Plan::where('nombre', 'hierro')->firstOrFail();
    Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'http://node.test/api/capacidad?')
        && $r->hasHeader('x-daemon-secret', 's') && ! $r->hasHeader('Authorization')
        && $r['memoria_mb'] == $plan->memoria_mb && $r['cpu_cores'] == $plan->cpu_cores && $r['uid'] === 'uid-cap');
});

it('si el plan entra, el cobro sigue como siempre', function () {
    Http::fake(['node.test/api/capacidad*' => Http::response(['success' => true, 'entra' => true])]);

    pagarHierro()->assertOk()->assertJson(['redirect_url' => 'https://sandbox.mp.test/pay']);
    expect(Pago::count())->toBe(1);
});

it('si Node no responde, da error o contesta otra cosa, se deja pasar el cobro', function (\Closure $respuesta) {
    Http::fake(['node.test/api/capacidad*' => $respuesta]);

    pagarHierro()->assertOk();
    expect(Pago::count())->toBe(1);
})->with([
    'caído' => fn () => fn () => throw new ConnectionException('timeout'),
    '500' => fn () => fn () => Http::response(['error' => 'x'], 500),
    '403' => fn () => fn () => Http::response(['error' => 'Acceso denegado'], 403),
    'sin entra' => fn () => fn () => Http::response(['success' => true]),
]);

it('el pago asistido también frena antes de dejar el pedido pendiente', function () {
    Http::fake(['node.test/api/capacidad*' => Http::response(['success' => true, 'entra' => false])]);

    $this->postJson('/api/checkout/asistido', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'medio' => 'uala'], $this->h)
        ->assertStatus(409)->assertJson(['codigo' => 'sin_capacidad']);
    expect(Pago::count())->toBe(0)->and(Suscripcion::count())->toBe(0);
});

it('un monto en pesos desactualizado se informa antes que la capacidad (no se consulta a Node)', function () {
    Http::fake();

    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'hierro', 'ciclo_meses' => 1, 'monto_ars' => 1], $this->h)->assertStatus(409)
        ->assertJsonMissing(['codigo' => 'sin_capacidad']);
    Http::assertNothingSent();
});
