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

it('el catálogo público sale de config/planes.php con la escalera nueva y los totales por ciclo', function () {
    $planes = collect($this->getJson('/api/plans')->assertOk()->json('planes'))->keyBy('nombre');

    expect($planes->keys()->all())->toBe(['redstone', 'hierro', 'cobre', 'oro', 'diamante', 'netherite', 'ghost-warrior', 'enterprise'])
        ->and($planes->only(['redstone', 'hierro', 'cobre', 'oro', 'diamante', 'netherite'])->map(fn ($p) => $p['precio_mensual'])->all())
        ->toEqual(['redstone' => 13.99, 'hierro' => 17.99, 'cobre' => 28.99, 'oro' => 46.99, 'diamante' => 85.99, 'netherite' => 107.99])
        ->and($planes['redstone']['precios'])->toEqual([1 => 13.99, 3 => 37.99, 6 => 70.99, 12 => 133.99])
        ->and($planes->map(fn ($p) => [$p['memoria_mb'], $p['cpu_cores'], $p['almacenamiento_gb'], $p['max_jugadores'], $p['consultas_ia']])->all())->toEqual([
            'redstone' => [7168, 2, 20, 4, 100], 'hierro' => [11264, 6, 40, 10, 300], 'cobre' => [23552, 8, 60, 20, 600],
            'oro' => [48128, 12, 80, 50, 1500], 'diamante' => [64512, 16, 120, 100, 4000], 'netherite' => [97280, 18, 150, null, 15000],
            'ghost-warrior' => [131072, 12, 400, null, null], 'enterprise' => [null, null, null, null, null],
        ])
        ->and($planes['oro']['estado'])->toBe('publicado');
});

it('el total en pesos de /api/plans es el mismo que cotiza y cobra Mercado Pago; sin tasa no se publican pesos', function () {
    $d = $this->getJson('/api/plans')->assertOk()->json();
    $red = collect($d['planes'])->firstWhere('nombre', 'redstone');
    expect((float) $d['tasa_ars'])->toBe(1000.0);
    foreach ([1, 3, 6, 12] as $ciclo) {
        $cot = $this->getJson("/api/checkout/cotizacion?plan_nombre=redstone&ciclo_meses={$ciclo}", $this->h)->assertOk()->json();
        expect((float) $red['precios_ars'][$ciclo])->toBe((float) $cot['monto_ars'])
            ->and((float) $red['precios'][$ciclo])->toBe((float) $cot['monto_usd']); // los USD no cambian
    }
    expect(collect($d['planes'])->firstWhere('nombre', 'enterprise')['precios_ars'])->toBeNull();

    config(['services.mercadopago.tasa_ars' => null]);
    $d = $this->getJson('/api/plans')->assertOk()->json();
    expect($d['tasa_ars'])->toBeNull()
        ->and(collect($d['planes'])->firstWhere('nombre', 'redstone')['precios_ars'])->toEqual([1 => null, 3 => null, 6 => null, 12 => null])
        ->and($d['paquetes_ia'][0]['precio_ars'])->toBeNull();
});

it('los créditos de Mine AI de un plan que no se vende no se publican, como su precio', function () {
    config(['planes.netherite.estado' => 'solo_cotizar']);
    $nether = collect($this->getJson('/api/plans')->json('planes'))->firstWhere('nombre', 'netherite');
    expect($nether['consultas_ia'])->toBeNull()->and($nether['precio_mensual'])->toBeNull()->and(config('planes.netherite.consultas_ia'))->toBe(15000);

    config(['planes.netherite.estado' => 'publicado']);
    $nether = collect($this->getJson('/api/plans')->json('planes'))->firstWhere('nombre', 'netherite');
    expect($nether['consultas_ia'])->toBe(15000)->and($nether['precio_mensual'])->toEqual(107.99);
});

it('el catálogo público incluye las reglas de la cantidad personalizada de créditos, con los paquetes como tramos', function () {
    $this->getJson('/api/plans')->assertOk()->assertJsonPath('creditos_personalizados', ['minimo' => 100, 'maximo' => 100000, 'multiplo' => 100,
        'tramos' => [['desde' => 100, 'precio_usd' => 2], ['desde' => 500, 'precio_usd' => 9], ['desde' => 1000, 'precio_usd' => 16]]]);

    config(['creditos.personalizado' => null]);
    $this->getJson('/api/plans')->assertJsonPath('creditos_personalizados', null);
});

it('el catálogo público incluye los paquetes de créditos extra de config/creditos.php', function () {
    $this->getJson('/api/plans')->assertOk()
        ->assertJsonPath('paquetes_ia', [['consultas' => 100, 'precio_usd' => 2, 'precio_ars' => 2000], ['consultas' => 500, 'precio_usd' => 9, 'precio_ars' => 9000], ['consultas' => 1000, 'precio_usd' => 16, 'precio_ars' => 16000]]);

    config(['creditos.paquetes' => [250 => 4.5]]);
    $this->getJson('/api/plans')->assertJsonPath('paquetes_ia', [['consultas' => 250, 'precio_usd' => 4.5, 'precio_ars' => 4500]]);
});

it('precios 2026-12: total fijo de cada ciclo para todos los planes que se venden', function () {
    $tabla = [
        'redstone' => [1 => 13.99, 3 => 37.99, 6 => 70.99, 12 => 133.99], 'hierro' => [1 => 17.99, 3 => 47.99, 6 => 90.99, 12 => 169.99],
        'cobre' => [1 => 28.99, 3 => 76.99, 6 => 145.99, 12 => 273.99], 'oro' => [1 => 46.99, 3 => 127.99, 6 => 241.99, 12 => 454.99],
        'diamante' => [1 => 85.99, 3 => 232.99, 6 => 438.99, 12 => 826.99], 'netherite' => [1 => 107.99, 3 => 290.99, 6 => 548.99, 12 => 1033.99],
    ];
    foreach ($tabla as $plan => $ciclos) {
        foreach ($ciclos as $ciclo => $usd) {
            expect(\App\Support\Catalogo::precio($plan, $ciclo))->toBe($usd);
        }
    }
    $this->getJson('/api/checkout/cotizacion?plan_nombre=redstone&ciclo_meses=12', $this->h)->assertOk()
        ->assertJson(['monto_usd' => 133.99, 'monto_ars' => 133990]);
    expect(\App\Support\Catalogo::precio('ghost-warrior', 12))->toBeNull()->and(\App\Support\Catalogo::precio('enterprise', 12))->toBeNull();
});

it('las funciones de cada plan: archivos en todos los que tienen precio, compartir desde Hierro, prueba solo en Redstone', function () {
    $f = collect($this->getJson('/api/plans')->json('planes'))->keyBy('nombre')->map(fn ($p) => $p['funciones']);
    expect($f->map(fn ($x) => $x['archivos'])->only(['redstone', 'hierro', 'cobre', 'oro', 'diamante'])->unique()->values()->all())->toBe([true])
        ->and($f->map(fn ($x) => $x['compartir'])->all())->toEqual(['redstone' => false, 'hierro' => true, 'cobre' => true, 'oro' => true,
            'diamante' => true, 'netherite' => true, 'ghost-warrior' => true, 'enterprise' => true])
        ->and($f->filter(fn ($x) => $x['prueba'])->keys()->all())->toBe(['redstone']);
});

it('Netherite se vende a US$ 99.99 con 15.000 créditos y sin límite de jugadores; Ghost Warrior y Enterprise son presupuesto a medida', function () {
    $planes = collect($this->getJson('/api/plans')->json('planes'))->keyBy('nombre');
    expect($planes['netherite']['estado'])->toBe('publicado')->and($planes['netherite']['precio_mensual'])->toEqual(107.99)
        ->and($planes['netherite']['max_jugadores'])->toBeNull()->and($planes['netherite']['consultas_ia'])->toBe(15000)
        ->and($planes['netherite']['prueba'])->toBeFalse()->and($planes['netherite']['presupuesto'])->toBeFalse()
        ->and($planes['ghost-warrior']['presupuesto'])->toBeTrue()->and($planes['enterprise']['presupuesto'])->toBeTrue()
        ->and($planes['enterprise']['id'])->toBeNull();
    $this->getJson('/api/checkout/cotizacion?plan_nombre=enterprise&ciclo_meses=1', $this->h)->assertStatus(422);
    $this->getJson('/api/checkout/cotizacion?plan_nombre=netherite&ciclo_meses=12', $this->h)->assertOk()->assertJson(['monto_usd' => 1033.99]);
});

it('cambiar un precio en el archivo cambia la landing, la cotización del checkout y el cobro', function () {
    config(['planes.oro.precio_mensual' => 42.5, 'planes.oro.precios' => []]); // sin precios fijos: los ciclos salen del descuento

    $oro = collect($this->getJson('/api/plans')->json('planes'))->firstWhere('nombre', 'oro');
    expect($oro['precio_mensual'])->toEqual(42.5)->and($oro['precios'][1])->toEqual(42.5)->and($oro['precios'][12])->toEqual(408);

    $this->getJson('/api/checkout/cotizacion?plan_nombre=oro&ciclo_meses=12', $this->h)->assertOk()
        ->assertJson(['monto_usd' => 408, 'monto_ars' => 408000]);

    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 42500], $this->h)->assertOk();
    expect((float) Pago::firstOrFail()->monto)->toBe(42.5)->and((float) Pago::firstOrFail()->monto_ars)->toBe(42500.0);
});

it('un plan solo_cotizar se muestra sin precio y no se puede comprar, cotizar ni probar', function () {
    config(['planes.netherite.estado' => 'solo_cotizar']);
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
    $this->postJson('/api/trial/start', ['plan_nombre' => 'redstone', 'confirma_condiciones' => true], $this->h)->assertStatus(422);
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
    expect((float) $oro->precio_mensual)->toBe(46.99)->and((int) $oro->memoria_mb)->toBe(48128)->and((int) $oro->cpu_cores)->toBe(12)
        ->and((float) $nether->precio_mensual)->toBe(107.99)->and($nether->max_jugadores)->toBeNull()->and((bool) $nether->visible)->toBeTrue()
        ->and((int) Plan::where('nombre', 'ghost-warrior')->value('memoria_mb'))->toBe(131072) // 128 GB
        ->and(Plan::where('nombre', 'enterprise')->exists())->toBeFalse(); // a cotizar sin specs: sin fila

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
        $this->postJson("/api/checkout/{$medio}", ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 46990], $this->h)->assertStatus(503);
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
        ->withArgs(fn ($plan, $ciclo, $monto, $ref) => $plan->nombre === 'oro' && $ciclo === 1 && $monto === 46.99 && str_starts_with($ref, 'PRO-'))
        ->andReturn('https://sandbox.mp.test/pay');
    $this->postJson('/api/checkout/transferencia_mp', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 46990], $this->h)
        ->assertOk()->assertJson(['redirect_url' => 'https://sandbox.mp.test/pay', 'monto_ars' => 46990]);

    // Mismo pedido que Mercado Pago: el webhook existente lo activa (no hay flujo ni webhook nuevo).
    $pago = Pago::firstOrFail();
    expect($pago->pasarela_pago)->toBe('mercadopago')->and($pago->estado)->toBe('pendiente')->and((float) $pago->monto_ars)->toBe(46990.0);

    // La preferencia real cobra esos mismos pesos y no excluye account_money ni ningún otro medio.
    cuentaMp(['test_data' => ['test_user' => true]]); // cuenta de prueba simulada (sin llamar a Mercado Pago)
    $cuerpo = (new \App\Services\MercadoPagoService())->cuerpoPreferencia(Plan::where('nombre', 'oro')->firstOrFail(), 1, 46.99, $pago->transaccion_id, null);
    expect((float) $cuerpo['items'][0]['unit_price'])->toBe(46990.0)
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
    $this->postJson('/api/checkout/transferencia_mp', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 46990], $this->h)->assertStatus(503);
    expect(Pago::count())->toBe(0);
});

it('con TRANSFERENCIA_HABILITADA en prueba el método aparece y crea el registro pendiente con referencia única', function () {
    config(['services.transferencia' => ['habilitada' => true, 'alias' => 'prueba.ficticia.alias', 'cbu' => '0000000000000000000000', 'titular' => 'Titular Ficticio', 'vence_horas' => 72]]);

    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('estados.transferencia', 'activo');
    $r = $this->postJson('/api/checkout/transferencia', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 46990], $this->h)->assertCreated()
        ->assertJsonPath('transferencia.alias', 'prueba.ficticia.alias');

    $pago = Pago::firstOrFail();
    expect($pago->estado)->toBe('pendiente')->and($pago->pasarela_pago)->toBe('transferencia')->and($pago->suscripcion->estado)->toBe('pendiente')
        ->and($pago->transaccion_id)->toBe($r->json('transferencia.referencia'))->not->toBeEmpty();

    // Otro pedido (otro plan) recibe otra referencia.
    $this->postJson('/api/checkout/transferencia', ['plan_nombre' => 'diamante', 'ciclo_meses' => 1, 'monto_ars' => 85990], $this->h)->assertCreated();
    expect(Pago::where('pasarela_pago', 'transferencia')->distinct()->count('transaccion_id'))->toBe(2);
});

it('con UALA_HABILITADO y sin credenciales Ualá no se muestra', function () {
    config(['services.uala' => ['habilitado' => true, 'modo' => 'prueba', 'username' => '', 'client_id' => '', 'client_secret_id' => '']]);
    Http::fake();

    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('estados.uala', 'oculto')->assertJsonPath('pasarelas.uala', false);
    $this->postJson('/api/checkout/uala', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 46990], $this->h)->assertStatus(503);
    Http::assertNothingSent();
});

it('con el flag encendido pero sin alias o CBU la transferencia no se muestra', function () {
    config(['services.transferencia' => ['habilitada' => true, 'alias' => '', 'cbu' => '', 'titular' => 'T', 'vence_horas' => 72]]);

    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('estados.transferencia', 'oculto')->assertJsonPath('pasarelas.transferencia', false);
    $this->postJson('/api/checkout/transferencia', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 46990], $this->h)->assertStatus(503);
});

it('con UALA_HABILITADO en prueba (API simulada) el método aparece y crea el registro pendiente', function () {
    config(['services.uala' => ['habilitado' => true, 'modo' => 'prueba', 'username' => 'u', 'client_id' => 'i', 'client_secret_id' => 's']]);
    Http::fake([
        'auth.stage.developers.ar.ua.la/*' => Http::response(['access_token' => 't', 'expires_in' => 86400]),
        'checkout.stage.developers.ar.ua.la/*' => Http::response(['uuid' => 'uuid-1', 'links' => ['checkout_link' => 'https://uala-checkout.com/orders/uuid-1']]),
    ]);

    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('estados.uala', 'activo');
    $this->postJson('/api/checkout/uala', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 46990], $this->h)->assertOk();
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
    $this->postJson('/api/checkout/googlepay', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 46990], $this->h)->assertStatus(422);
    $this->postJson('/api/checkout/asistido', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'medio' => 'googlepay'], $this->h)->assertStatus(422);
    expect(Pago::count())->toBe(0);
});

it('de Hierro a Netherite el heap de la JVM es la RAM publicada menos 1 GB', function () {
    foreach (['hierro' => 11264, 'cobre' => 23552, 'oro' => 48128, 'diamante' => 64512, 'netherite' => 97280] as $nombre => $ram) {
        $p = App\Support\Catalogo::plan($nombre);
        expect($p['memoria_mb'])->toBe($ram)->and($p['heap_mb'])->toBe($ram - 1024);
    }
});
