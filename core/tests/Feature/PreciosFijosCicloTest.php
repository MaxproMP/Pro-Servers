<?php

use App\Models\Pago;
use App\Models\Plan;
use App\Services\AuditLogService;
use App\Support\Catalogo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->mock(AuditLogService::class)->shouldIgnoreMissing();
    config(['app.url' => 'https://proservers.test', 'services.daemon.secret' => 's']);
    $this->mp = fakeMp(); // PAGOS_ACTIVOS=true, MP en modo prueba, tasa 1000
    Cache::flush();
    $this->h = tokenFirebase('uid-fijo', 'fijo@gmail.com');
    $this->postJson('/api/login', [], $this->h)->assertOk();
});

it('el precio fijo de un ciclo se usa en la landing, la cotización y el cobro', function () {
    $redstone = collect($this->getJson('/api/plans')->json('planes'))->firstWhere('nombre', 'redstone');
    expect($redstone['precios'])->toEqual([1 => 13.99, 3 => 37.99, 6 => 70.99, 12 => 133.99])
        ->and($redstone['precios_ars'])->toEqual([1 => 13990, 3 => 37990, 6 => 70990, 12 => 133990]);

    $this->getJson('/api/checkout/cotizacion?plan_nombre=redstone&ciclo_meses=3', $this->h)->assertOk()
        ->assertJson(['monto_usd' => 37.99, 'monto_ars' => 37990]);

    $this->mp->shouldReceive('crearPreferencia')->once()
        ->withArgs(fn ($plan, $ciclo, $monto) => $plan->nombre === 'redstone' && $ciclo === 3 && $monto === 37.99)
        ->andReturn('https://sandbox.mp.test/pay');
    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'redstone', 'ciclo_meses' => 3, 'monto_ars' => 37990], $this->h)->assertOk();
    expect((float) Pago::firstOrFail()->monto)->toBe(37.99)->and((float) Pago::firstOrFail()->monto_ars)->toBe(37990.0);
});

it('el monto en pesos calculado con la fórmula vieja ya no se acepta', function () {
    $this->mp->shouldNotReceive('crearPreferencia');
    // 13,99 x 3 con 10 % = 37,77: es lo que daría el descuento, no el precio fijo.
    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'redstone', 'ciclo_meses' => 3, 'monto_ars' => 37770], $this->h)->assertStatus(409);
    expect(Pago::count())->toBe(0);
});

it('un ciclo sin precio fijo sale del precio mensual con el descuento estándar', function () {
    config(['planes.hierro.precios' => [12 => 150.00]]);
    expect(Catalogo::precio('hierro', 12))->toBe(150.0)
        ->and(Catalogo::precio('hierro', 3))->toBe(round(17.99 * 3 * 0.9, 2))
        ->and(Catalogo::precio('hierro', 6))->toBe(round(17.99 * 6 * 0.85, 2))
        ->and(Catalogo::precio('hierro', 1))->toBe(17.99);
});

it('el mensual siempre es precio_mensual, aunque precios traiga un valor para 1 mes (el plan queda sin vender)', function () {
    config(['planes.hierro.precios' => [1 => 5.00]]);
    expect(Catalogo::comprable('hierro'))->toBeFalse()->and(Catalogo::precio('hierro', 1))->toBeNull();
});

it('un precio fijo inválido deja el plan sin vender, sin cotizar y sin sincronizar', function (mixed $precios) {
    config(['planes.hierro.precios' => $precios]);
    expect(Catalogo::comprable('hierro'))->toBeFalse()->and(Catalogo::precio('hierro', 3))->toBeNull();
    $this->getJson('/api/checkout/cotizacion?plan_nombre=hierro&ciclo_meses=3', $this->h)->assertStatus(422);
    $this->artisan('planes:sincronizar')->assertFailed();
    expect((float) Plan::where('nombre', 'hierro')->value('precio_mensual'))->toBe(9.0);
})->with([
    'ciclo inexistente' => [[2 => 30.00]],
    'monto cero' => [[3 => 0]],
    'monto negativo' => [[6 => -1]],
    'no numérico' => [[12 => 'gratis']],
    'no es una lista' => ['133.99'],
]);
