<?php

use App\Models\Pago;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->mock(AuditLogService::class)->shouldIgnoreMissing();
    config(['app.url' => 'https://proservers.test', 'services.daemon.secret' => 's']);
    $this->mp = fakeMp(); // PAGOS_ACTIVOS=true, MP en modo prueba, tasa 1000
    Cache::flush();
    $this->h = tokenFirebase('uid-cat', 'catalogo@gmail.com');
    $this->postJson('/api/login', [], $this->h)->assertOk();
});

// ---------- 1. Catálogo en config/planes.php ----------

it('el catálogo público sale de config/planes.php con los precios de borrador y los totales por ciclo', function () {
    $planes = collect($this->getJson('/api/plans')->assertOk()->json('planes'))->keyBy('nombre');

    expect($planes->keys()->all())->toBe(['redstone', 'hierro', 'cobre', 'oro', 'diamante', 'netherite', 'ghost-warrior'])
        ->and($planes->only(['redstone', 'hierro', 'cobre', 'oro', 'diamante'])->map(fn ($p) => $p['precio_mensual'])->all())
        ->toEqual(['redstone' => 10, 'hierro' => 15, 'cobre' => 20, 'oro' => 40, 'diamante' => 80])
        ->and($planes['redstone']['precios'])->toEqual([1 => 10, 3 => 27, 6 => 51, 12 => 96])
        ->and($planes['redstone']['memoria_mb'])->toBe(8192)
        ->and($planes['diamante']['memoria_mb'])->toBe(65536)
        ->and($planes['oro']['estado'])->toBe('publicado');
});

it('cambiar un precio en el archivo cambia la landing, la cotización del checkout y el cobro', function () {
    config(['planes.oro.precio_mensual' => 42.5, 'planes.oro.precio_anual' => 400]);

    $oro = collect($this->getJson('/api/plans')->json('planes'))->firstWhere('nombre', 'oro');
    expect($oro['precio_mensual'])->toEqual(42.5)->and($oro['precios'][1])->toEqual(42.5)->and($oro['precios'][12])->toEqual(400);

    $this->getJson('/api/checkout/cotizacion?plan_nombre=oro&ciclo_meses=12', $this->h)->assertOk()
        ->assertJson(['monto_usd' => 400, 'monto_ars' => 400000]);

    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 42500], $this->h)->assertOk();
    expect((float) Pago::firstOrFail()->monto)->toBe(42.5)->and((float) Pago::firstOrFail()->monto_ars)->toBe(42500.0);
});

it('un plan solo_cotizar se muestra sin precio y no se puede comprar, cotizar ni probar', function () {
    $nether = collect($this->getJson('/api/plans')->json('planes'))->firstWhere('nombre', 'netherite');
    expect($nether['estado'])->toBe('solo_cotizar')->and($nether['precio_mensual'])->toBeNull()
        ->and($nether['precios'])->toBeNull()->and($nether['prueba'])->toBeFalse();

    $this->mp->shouldNotReceive('crearPreferencia');
    $this->getJson('/api/checkout/cotizacion?plan_nombre=netherite&ciclo_meses=1', $this->h)->assertStatus(422)->assertJson(['solo_cotizar' => true]);
    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'netherite', 'ciclo_meses' => 1, 'monto_ars' => 45000], $this->h)
        ->assertStatus(422)->assertJson(['solo_cotizar' => true]);
    $this->postJson('/api/checkout/asistido', ['plan_nombre' => 'ghost-warrior', 'ciclo_meses' => 1, 'medio' => 'transferencia'], $this->h)->assertStatus(422);

    expect(Pago::count())->toBe(0)->and(Suscripcion::count())->toBe(0);
});

it('un plan publicado pasado a solo_cotizar deja de venderse y de ofrecer prueba', function () {
    config(['planes.redstone.estado' => 'solo_cotizar']);

    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'redstone', 'ciclo_meses' => 1, 'monto_ars' => 10000], $this->h)->assertStatus(422);
    $this->postJson('/api/trial/start', ['plan_nombre' => 'redstone'], $this->h)->assertStatus(422);
    expect(Suscripcion::count())->toBe(0);
});

it('un plan oculto no aparece en el catálogo ni se vende', function () {
    config(['planes.cobre.estado' => 'oculto']);

    expect(collect($this->getJson('/api/plans')->json('planes'))->pluck('nombre'))->not->toContain('cobre');
    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'cobre', 'ciclo_meses' => 1, 'monto_ars' => 20000], $this->h)->assertStatus(422);
    expect(Pago::count())->toBe(0);
});

it('planes:sincronizar copia el catálogo a la tabla planes; el simulacro no cambia nada', function () {
    $this->artisan('planes:sincronizar --dry-run')->assertSuccessful();
    expect((float) Plan::where('nombre', 'oro')->value('precio_mensual'))->toBe(15.0); // valor viejo de la migración

    $this->artisan('planes:sincronizar')->assertSuccessful();
    $oro = Plan::where('nombre', 'oro')->firstOrFail();
    $nether = Plan::where('nombre', 'netherite')->firstOrFail();
    expect((float) $oro->precio_mensual)->toBe(40.0)->and((int) $oro->memoria_mb)->toBe(32768)
        ->and((float) $nether->precio_mensual)->toBe(0.0)->and((bool) $nether->visible)->toBeTrue();

    config(['planes.cobre.estado' => 'oculto']);
    $this->artisan('planes:sincronizar')->assertSuccessful();
    expect((bool) Plan::where('nombre', 'cobre')->value('visible'))->toBeFalse();
});

it('planes:sincronizar rechaza un plan publicado sin precio y no lo toca', function () {
    config(['planes.hierro.precio_mensual' => null]);
    $this->artisan('planes:sincronizar')->assertFailed();
    expect((float) Plan::where('nombre', 'hierro')->value('precio_mensual'))->toBe(9.0);
});

// ---------- 3. Flags de medios de pago ----------

it('con todos los flags apagados el checkout muestra solo Mercado Pago (y su tarjeta); el resto, Próximamente', function () {
    // Aunque estén cargados los datos de transferencia y las credenciales de Ualá, sin flag no se activan.
    config([
        'services.transferencia' => ['habilitada' => false, 'alias' => 'a.b.c', 'cbu' => '0000000000000000000000', 'titular' => 'T', 'vence_horas' => 72],
        'services.uala' => ['habilitado' => false, 'modo' => 'prueba', 'username' => 'u', 'client_id' => 'i', 'client_secret_id' => 's'],
        'services.mercadopago.transferencia_habilitada' => false,
    ]);
    Http::fake();
    $this->mp->shouldNotReceive('crearPreferencia');

    $r = $this->getJson('/api/checkout/pasarelas', $this->h)->assertOk();
    expect($r->json('estados'))->toBe([
        'mercadopago' => 'activo', 'tarjeta' => 'activo', 'transferencia_mp' => 'proximamente', 'uala' => 'proximamente', 'transferencia' => 'proximamente',
    ]);
    foreach (['transferencia', 'uala', 'transferencia_mp'] as $medio) {
        $this->postJson("/api/checkout/{$medio}", ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)->assertStatus(503);
    }
    Http::assertNothingSent();
    expect(Pago::count())->toBe(0);
});

it('los valores por defecto de .env dejan los tres flags apagados', function () {
    $services = require base_path('config/services.php');
    expect($services['transferencia']['habilitada'])->toBeFalse()
        ->and($services['uala']['habilitado'])->toBeFalse()
        ->and($services['mercadopago']['transferencia_habilitada'])->toBeFalse()
        ->and($services)->not->toHaveKey('googlepay')
        ->and($services['mercadopago']['modo'])->toBe('prueba');
})->skip(fn () => getenv('TRANSFERENCIA_HABILITADA') !== false || getenv('UALA_HABILITADO') !== false || getenv('MP_TRANSFERENCIA_HABILITADA') !== false, 'el entorno define los flags');

it('Transferencia con Mercado Pago usa la misma preferencia de Checkout Pro, con el mismo monto en ARS y sin excluir medios', function () {
    config(['services.mercadopago.transferencia_habilitada' => true]);
    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('estados.transferencia_mp', 'activo')->assertJsonPath('pasarelas.transferencia_mp', true);

    $this->mp->shouldReceive('crearPreferencia')->once()
        ->withArgs(fn ($plan, $ciclo, $monto, $ref) => $plan->nombre === 'oro' && $ciclo === 1 && $monto === 40.0 && str_starts_with($ref, 'PRO-'))
        ->andReturn('https://sandbox.mp.test/pay');
    $this->postJson('/api/checkout/transferencia_mp', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)
        ->assertOk()->assertJson(['redirect_url' => 'https://sandbox.mp.test/pay', 'monto_ars' => 40000]);

    // Mismo pedido que Mercado Pago: el webhook existente lo activa (no hay flujo ni webhook nuevo).
    $pago = Pago::firstOrFail();
    expect($pago->pasarela_pago)->toBe('mercadopago')->and($pago->estado)->toBe('pendiente')->and((float) $pago->monto_ars)->toBe(40000.0);

    // La preferencia real cobra esos mismos pesos y no excluye account_money ni ningún otro medio.
    cuentaMp(['test_data' => ['test_user' => true]]); // cuenta de prueba simulada (sin llamar a Mercado Pago)
    $cuerpo = (new \App\Services\MercadoPagoService())->cuerpoPreferencia(Plan::where('nombre', 'oro')->firstOrFail(), 1, 40.0, $pago->transaccion_id, null);
    expect((float) $cuerpo['items'][0]['unit_price'])->toBe(40000.0)
        ->and($cuerpo['items'][0]['currency_id'])->toBe('ARS')
        ->and($cuerpo)->not->toHaveKey('payment_methods')
        ->and(json_encode($cuerpo))->not->toContain('excluded');
});

it('Transferencia con Mercado Pago: flag apagado es Próximamente; encendido sin credenciales de MP no se muestra', function () {
    $this->mp->shouldNotReceive('crearPreferencia');
    config(['services.mercadopago.transferencia_habilitada' => false]);
    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('estados.transferencia_mp', 'proximamente')->assertJsonPath('pasarelas.transferencia_mp', false);

    config(['services.mercadopago.transferencia_habilitada' => true, 'services.mercadopago.access_token' => '']);
    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('estados.transferencia_mp', 'oculto')->assertJsonPath('pasarelas.transferencia_mp', false);
    $this->postJson('/api/checkout/transferencia_mp', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)->assertStatus(503);
    expect(Pago::count())->toBe(0);
});

it('con TRANSFERENCIA_HABILITADA en prueba el método aparece y crea el registro pendiente con referencia única', function () {
    config(['services.transferencia' => ['habilitada' => true, 'alias' => 'prueba.ficticia.alias', 'cbu' => '0000000000000000000000', 'titular' => 'Titular Ficticio', 'vence_horas' => 72]]);

    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('estados.transferencia', 'activo');
    $r = $this->postJson('/api/checkout/transferencia', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)->assertCreated()
        ->assertJsonPath('transferencia.alias', 'prueba.ficticia.alias');

    $pago = Pago::firstOrFail();
    expect($pago->estado)->toBe('pendiente')->and($pago->pasarela_pago)->toBe('transferencia')->and($pago->suscripcion->estado)->toBe('pendiente')
        ->and($pago->transaccion_id)->toBe($r->json('transferencia.referencia'))->not->toBeEmpty();

    // Otro pedido (otro plan) recibe otra referencia.
    $this->postJson('/api/checkout/transferencia', ['plan_nombre' => 'diamante', 'ciclo_meses' => 1, 'monto_ars' => 80000], $this->h)->assertCreated();
    expect(Pago::where('pasarela_pago', 'transferencia')->distinct()->count('transaccion_id'))->toBe(2);
});

it('con UALA_HABILITADO y sin credenciales Ualá no se muestra', function () {
    config(['services.uala' => ['habilitado' => true, 'modo' => 'prueba', 'username' => '', 'client_id' => '', 'client_secret_id' => '']]);
    Http::fake();

    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('estados.uala', 'oculto')->assertJsonPath('pasarelas.uala', false);
    $this->postJson('/api/checkout/uala', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)->assertStatus(503);
    Http::assertNothingSent();
});

it('con el flag encendido pero sin alias o CBU la transferencia no se muestra', function () {
    config(['services.transferencia' => ['habilitada' => true, 'alias' => '', 'cbu' => '', 'titular' => 'T', 'vence_horas' => 72]]);

    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('estados.transferencia', 'oculto')->assertJsonPath('pasarelas.transferencia', false);
    $this->postJson('/api/checkout/transferencia', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)->assertStatus(503);
});

it('con UALA_HABILITADO en prueba (API simulada) el método aparece y crea el registro pendiente', function () {
    config(['services.uala' => ['habilitado' => true, 'modo' => 'prueba', 'username' => 'u', 'client_id' => 'i', 'client_secret_id' => 's']]);
    Http::fake([
        'auth.stage.developers.ar.ua.la/*' => Http::response(['access_token' => 't', 'expires_in' => 86400]),
        'checkout.stage.developers.ar.ua.la/*' => Http::response(['uuid' => 'uuid-1', 'links' => ['checkout_link' => 'https://uala-checkout.com/orders/uuid-1']]),
    ]);

    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('estados.uala', 'activo');
    $this->postJson('/api/checkout/uala', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)->assertOk();
    expect(Pago::firstOrFail()->estado)->toBe('pendiente');
});

it('Google Pay no existe: no aparece con ninguna combinación de flags y no se puede pedir', function () {
    $credUala = ['modo' => 'prueba', 'username' => 'u', 'client_id' => 'i', 'client_secret_id' => 's'];
    $transf = ['alias' => 'prueba.ficticia.alias', 'cbu' => '0000000000000000000000', 'titular' => 'Titular Ficticio', 'vence_horas' => 72];
    foreach ([[false, false], [true, false], [false, true], [true, true]] as [$uala, $tr]) {
        config(['services.uala' => ['habilitado' => $uala] + $credUala, 'services.transferencia' => ['habilitada' => $tr] + $transf]);
        $r = $this->getJson('/api/checkout/pasarelas', $this->h)->assertOk();
        expect($r->json('estados'))->not->toHaveKey('googlepay')
            ->and($r->json('pasarelas'))->not->toHaveKey('googlepay')
            ->and($r->json('asistidos'))->not->toHaveKey('googlepay');
    }
    $this->postJson('/api/checkout/googlepay', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)->assertStatus(422);
    $this->postJson('/api/checkout/asistido', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'medio' => 'googlepay'], $this->h)->assertStatus(422);
    expect(Pago::count())->toBe(0);
});
