<?php

use App\Http\Middleware\FirebaseTokenMiddleware;
use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Suscripcion;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Estos tests prueban la mecánica de cobro, no el catálogo: el precio de Oro queda fijo en 40 USD (40.000 ARS con tasa 1000).
    config(['planes.oro.precio_mensual' => 40.00, 'planes.oro.precios' => []]); // ciclos con el descuento estándar
    $this->eventos = [];
    $this->mock(AuditLogService::class)->shouldReceive('record')->andReturnUsing(function (string $evento) {
        $this->eventos[] = $evento;

        return new \App\Models\AuditEvent();
    })->byDefault();
    config(['app.url' => 'https://proservers.test', 'services.daemon.secret' => 's']);
    $this->mp = fakeMp(); // PAGOS_ACTIVOS=true, tasa 1000
    Cache::flush();
    $this->h = tokenFirebase('uid-mp', 'metodos@gmail.com');
    $this->postJson('/api/login', [], $this->h)->assertOk();
});

function conTransferencia(): void
{
    config(['services.transferencia' => ['habilitada' => true, 'alias' => 'alias.de.prueba', 'cbu' => '0000000000000000000000', 'titular' => 'Titular de Prueba', 'vence_horas' => 72]]);
}

function conUala(bool $habilitado = true): void
{
    config(['services.uala' => ['habilitado' => $habilitado, 'modo' => 'prueba', 'username' => 'usuario-prueba', 'client_id' => 'id-prueba', 'client_secret_id' => 'secreto-prueba']]);
}

function pedirTransferencia(?array $h = null, int $ciclo = 1)
{
    return test()->postJson('/api/checkout/transferencia', ['plan_nombre' => 'oro', 'ciclo_meses' => $ciclo, 'monto_ars' => arsDe('oro', $ciclo)], $h ?? test()->h);
}

function staffPagos(string $rol = 'admin'): Cliente
{
    static $n = 0;
    $n++;
    test()->withoutMiddleware(FirebaseTokenMiddleware::class);

    return Cliente::create(['firebase_uid' => "uid-staff-$n", 'email' => "staff$n@test.com", 'username' => "staff$n", 'nombre' => 'Staff', 'password' => 'x', 'role' => $rol, 'plan_activo' => 'ninguno']);
}

// ---------- 1. Monto en pesos ----------

it('la cotización calcula el total en ARS en el servidor, con el descuento del ciclo y la tasa de Mercado Pago', function () {
    $this->getJson('/api/checkout/cotizacion?plan_nombre=oro&ciclo_meses=3', $this->h)->assertOk()
        ->assertJson(['monto_usd' => 108.0, 'monto_ars' => 108000, 'tasa_ars' => 1000, 'ciclo_meses' => 3]);
});

it('si el monto en pesos que vio el cliente no coincide con el del servidor, no se crea el cobro', function (string $medio) {
    conTransferencia();
    $this->mp->shouldNotReceive('crearPreferencia');

    $this->postJson("/api/checkout/{$medio}", ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 39000], $this->h)
        ->assertStatus(409)->assertJson(['monto_ars' => 40000, 'error' => 'El monto en pesos cambió. Revisá el nuevo total y confirmá de nuevo.']);

    expect(Pago::count())->toBe(0)->and(Suscripcion::count())->toBe(0);
})->with(['mercadopago', 'transferencia']);

it('el pago de Mercado Pago guarda el monto en pesos y el webhook lo valida contra ese monto aunque cambie la tasa', function () {
    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)->assertOk()
        ->assertJson(['monto_ars' => 40000]);
    $pago = Pago::latest('id')->firstOrFail();
    expect((float) $pago->monto_ars)->toBe(40000.0);

    config(['services.mercadopago.tasa_ars' => 1200]); // la tasa cambia antes de que llegue el aviso
    mpPago($this->mp, '555', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 40000.0]);
    Http::fake(['*' => Http::response(['success' => true])]);
    $ts = '1700000000';
    $this->postJson('/api/webhooks/mercadopago', ['type' => 'payment', 'data' => ['id' => '555']], [
        'x-signature' => "ts={$ts},v1=".hash_hmac('sha256', "id:555;request-id:r;ts:{$ts};", 'mp-secret'), 'x-request-id' => 'r',
    ])->assertOk();

    expect($pago->fresh()->estado)->toBe('completado');
});

// ---------- 2. Transferencia ----------

it('sin alias, CBU o titular la transferencia aparece no disponible y no crea nada', function () {
    // Fijado en el test: no depende de las variables TRANSFERENCIA_* del entorno donde corre la suite.
    config(['services.transferencia' => ['habilitada' => true, 'alias' => null, 'cbu' => null, 'titular' => null, 'vence_horas' => 72]]);
    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('pasarelas.transferencia', false)
        ->assertJsonPath('estados.transferencia', 'oculto');
    pedirTransferencia()->assertStatus(503);
    expect(Pago::count())->toBe(0);
});

it('la transferencia crea un pago pendiente con monto ARS fijo, referencia corta y vencimiento, con los datos de la cuenta', function () {
    conTransferencia();
    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('pasarelas.transferencia', true);

    $r = pedirTransferencia()->assertCreated()->json('transferencia');
    $pago = Pago::latest('id')->firstOrFail();

    expect($r['alias'])->toBe('alias.de.prueba')->and($r['cbu'])->toBe('0000000000000000000000')->and($r['titular'])->toBe('Titular de Prueba')
        ->and($r['monto_ars'])->toEqual(40000)->and($r['referencia'])->toMatch('/^TR-[A-HJ-NP-Z2-9]{6}$/')
        ->and($pago->estado)->toBe('pendiente')->and($pago->pasarela_pago)->toBe('transferencia')
        ->and($pago->transaccion_id)->toBe($r['referencia'])
        ->and((int) round(now()->diffInHours($pago->vence_at)))->toBe(72)
        ->and($pago->suscripcion->estado)->toBe('pendiente');

    // El monto quedó fijo: si después cambia la tasa, el pedido sigue igual.
    config(['services.mercadopago.tasa_ars' => 1300]);
    $this->getJson("/api/checkout/transferencia/{$r['referencia']}", $this->h)->assertOk()->assertJsonPath('transferencia.monto_ars', 40000);
});

it('el vencimiento de la transferencia se configura por variable de entorno', function () {
    conTransferencia();
    config(['services.transferencia.vence_horas' => 24]);
    pedirTransferencia()->assertCreated();
    expect((int) round(now()->diffInHours(Pago::latest('id')->first()->vence_at)))->toBe(24);
});

it('reintentar la transferencia no duplica el pedido, y cada pedido tiene su propia referencia', function () {
    conTransferencia();
    $a = pedirTransferencia()->assertCreated()->json('transferencia.referencia');
    expect(pedirTransferencia()->json('transferencia.referencia'))->toBe($a);

    $otro = tokenFirebase('uid-otro', 'otro@gmail.com');
    $this->postJson('/api/login', [], $otro)->assertOk();
    $b = pedirTransferencia($otro)->assertCreated()->json('transferencia.referencia');

    expect($b)->not->toBe($a)->and(Pago::count())->toBe(2);
    // el verificador simulado responde por el último tokenFirebase(): se vuelve al cliente original
    $this->h = tokenFirebase('uid-mp', 'metodos@gmail.com');
    $this->getJson("/api/checkout/transferencia/{$b}", $this->h)->assertNotFound(); // solo la propia
    $this->getJson("/api/checkout/transferencia/{$a}", $this->h)->assertOk();
});

it('el staff confirma la transferencia: activa la suscripción por ActivadorPagos y registra quién y cuándo; confirmar dos veces no duplica', function () {
    conTransferencia();
    Http::fake(['*' => Http::response(['success' => true])]);
    $ref = pedirTransferencia()->json('transferencia.referencia');
    $pago = Pago::where('transaccion_id', $ref)->firstOrFail();
    $admin = staffPagos();

    $this->actingAs($admin)->postJson('/api/admin/accounting/confirm', ['pago_id' => $pago->id, 'medio_pago' => 'transferencia'])
        ->assertOk()->assertJson(['activado' => true]);
    $sub = $pago->suscripcion->fresh();
    expect($pago->fresh()->estado)->toBe('completado')->and($sub->estado)->toBe('activa')
        ->and($pago->fresh()->confirmado_por_id)->toBe($admin->id)->and($pago->fresh()->confirmado_at)->not->toBeNull()
        ->and($this->eventos)->toContain('admin.payment_confirmed');

    $vence = $sub->fecha_vencimiento;
    $this->actingAs($admin)->postJson('/api/admin/accounting/confirm', ['pago_id' => $pago->id, 'medio_pago' => 'transferencia'])->assertStatus(422);
    expect($sub->fresh()->fecha_vencimiento->equalTo($vence))->toBeTrue();
});

it('una transferencia vencida pasa a vencido, no activa nada y solo se acredita con acción explícita del staff', function () {
    conTransferencia();
    Http::fake(['*' => Http::response(['success' => true])]);
    $pago = Pago::where('transaccion_id', pedirTransferencia()->json('transferencia.referencia'))->firstOrFail();

    $this->travel(73)->hours();
    $this->artisan('pagos:vencer-transferencias')->assertSuccessful();
    expect($pago->fresh()->estado)->toBe('vencido')->and($pago->suscripcion->fresh()->estado)->toBe('cancelada')
        ->and($this->eventos)->toContain('billing.transfer.expired');

    // ActivadorPagos tampoco lo acredita por su cuenta
    expect(app(\App\Services\ActivadorPagos::class)->completar($pago->fresh(), 'transferencia'))->toBeFalse();

    $admin = staffPagos();
    $this->actingAs($admin)->postJson('/api/admin/accounting/confirm', ['pago_id' => $pago->id, 'medio_pago' => 'transferencia'])
        ->assertStatus(409)->assertJson(['vencido' => true]);
    expect($pago->fresh()->estado)->toBe('vencido');

    $this->actingAs($admin)->postJson('/api/admin/accounting/confirm', ['pago_id' => $pago->id, 'medio_pago' => 'transferencia', 'forzar_vencido' => true])->assertOk();
    expect($pago->fresh()->estado)->toBe('completado')->and($pago->suscripcion->fresh()->estado)->toBe('activa');
});

it('con el plazo cumplido pero antes de que corra el scheduler, tampoco se confirma sin acción explícita', function () {
    conTransferencia();
    $pago = Pago::where('transaccion_id', pedirTransferencia()->json('transferencia.referencia'))->firstOrFail();
    $this->travel(80)->hours();

    $this->actingAs(staffPagos())->postJson('/api/admin/accounting/confirm', ['pago_id' => $pago->id, 'medio_pago' => 'transferencia'])->assertStatus(409);
    expect($pago->fresh()->estado)->toBe('pendiente');
});

it('el simulacro de vencimiento no cambia nada', function () {
    conTransferencia();
    $pago = Pago::where('transaccion_id', pedirTransferencia()->json('transferencia.referencia'))->firstOrFail();
    $this->travel(73)->hours();
    $this->artisan('pagos:vencer-transferencias --dry-run')->assertSuccessful();
    expect($pago->fresh()->estado)->toBe('pendiente');
});

it('el cliente no puede confirmar su propio pago, ni siquiera si es staff', function () {
    conTransferencia();
    $pago = Pago::where('transaccion_id', pedirTransferencia()->json('transferencia.referencia'))->firstOrFail();

    // cliente común: la ruta es solo de staff
    $this->postJson('/api/admin/accounting/confirm', ['pago_id' => $pago->id, 'medio_pago' => 'transferencia'], $this->h)->assertForbidden();
    expect($pago->fresh()->estado)->toBe('pendiente');

    // staff con un pedido propio
    $yo = Cliente::where('firebase_uid', 'uid-mp')->firstOrFail();
    $yo->update(['role' => 'admin']);
    $this->withoutMiddleware(FirebaseTokenMiddleware::class);
    $this->actingAs($yo->fresh())->postJson('/api/admin/accounting/confirm', ['pago_id' => $pago->id, 'medio_pago' => 'transferencia'])->assertForbidden();
    expect($pago->fresh()->estado)->toBe('pendiente');
});

// ---------- 3/4. Ualá ----------

it('con UALA_HABILITADO=false Ualá no aparece y no se llama a ninguna API, aunque haya credenciales', function () {
    conUala(false);
    Http::fake();

    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('pasarelas.uala', false);
    $this->postJson('/api/checkout/uala', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)->assertStatus(503);
    $this->postJson('/api/webhooks/uala', ['uuid' => 'abcdef12-3456', 'status' => 'APPROVED'])->assertOk()->assertJson(['status' => 'ignorado']);

    Http::assertNothingSent();
    expect(Pago::count())->toBe(0);
});

it('con el flag y sin credenciales Ualá queda no disponible', function () {
    config(['services.uala' => ['habilitado' => true, 'modo' => 'prueba', 'username' => 'u', 'client_id' => '', 'client_secret_id' => '']]);
    $this->getJson('/api/checkout/pasarelas', $this->h)->assertJsonPath('pasarelas.uala', false);
});

/** Ualá simulado: token, creación de orden y consulta de orden con el estado dado. */
function fakeUala(string $estadoOrden = 'APPROVED', ?float $montoOrden = 40000.0, ?string $ref = null): void
{
    Http::fake([
        'auth.stage.developers.ar.ua.la/v2/api/auth/token' => Http::response(['access_token' => 'token-falso', 'expires_in' => 86400, 'token_type' => 'Bearer']),
        'checkout.stage.developers.ar.ua.la/v2/api/checkout' => Http::response(['uuid' => 'uuid-orden-1', 'amount' => 40000, 'status' => 'PENDING', 'external_reference' => 'x', 'links' => ['checkout_link' => 'https://uala-checkout.com/orders/uuid-orden-1', 'success' => '', 'failed' => '']]),
        'checkout.stage.developers.ar.ua.la/v2/api/orders/*' => fn (HttpRequest $r) => Http::response(['uuid' => 'uuid-orden-1', 'status' => $estadoOrden, 'amount' => $montoOrden, 'external_reference' => $ref ?? Pago::where('pasarela_pago', 'uala')->value('transaccion_id')]),
        '*' => Http::response(['success' => true]), // demonio (límites del plan)
    ]);
}

it('con el flag y credenciales de prueba se crea el link de Ualá y se registra la referencia de la orden', function () {
    conUala();
    fakeUala();

    $this->postJson('/api/checkout/uala', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)->assertOk()
        ->assertJson(['redirect_url' => 'https://uala-checkout.com/orders/uuid-orden-1', 'monto_ars' => 40000]);

    $pago = Pago::latest('id')->firstOrFail();
    expect($pago->pasarela_pago)->toBe('uala')->and($pago->estado)->toBe('pendiente')
        ->and($pago->referencia_pasarela)->toBe('uuid-orden-1')->and((float) $pago->monto_ars)->toBe(40000.0);

    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/auth/token') && $r['grant_type'] === 'client_credentials' && $r['client_secret_id'] === 'secreto-prueba');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v2/api/checkout') && $r->hasHeader('Authorization', 'Bearer token-falso')
        && $r['amount'] === '40000.00' && $r['external_reference'] === $pago->transaccion_id
        && $r['notification_url'] === 'https://proservers.test/api/webhooks/uala'
        && str_starts_with($r['callback_success'], 'https://proservers.test/pago/exito') && str_contains($r['callback_fail'], 'estado=error'));

    // el token se reutiliza (vence a las 24 h)
    $this->postJson('/api/checkout/uala', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)->assertOk();
    expect(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/auth/token'))->count())->toBe(1);
});

it('si Ualá no responde, el pedido queda fallido y no activa nada', function () {
    conUala();
    Http::fake(['*/auth/token' => Http::response(['access_token' => 't', 'expires_in' => 86400]), '*/v2/api/checkout' => Http::response(['message' => 'x'], 500)]);

    $this->postJson('/api/checkout/uala', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)->assertStatus(502);
    expect(Pago::first()->estado)->toBe('fallido')->and(Suscripcion::first()->estado)->toBe('cancelada');
});

it('el aviso de Ualá se verifica reconsultando la orden: solo APPROVED, del pedido y por el monto exacto activa la suscripción', function () {
    conUala();
    fakeUala('APPROVED');
    $this->postJson('/api/checkout/uala', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)->assertOk();
    $pago = Pago::latest('id')->firstOrFail();

    $this->postJson('/api/webhooks/uala', ['uuid' => 'uuid-orden-1', 'status' => 'APPROVED', 'external_reference' => $pago->transaccion_id])->assertOk()->assertJson(['status' => 'ok']);
    expect($pago->fresh()->estado)->toBe('completado')->and($pago->suscripcion->fresh()->estado)->toBe('activa')
        ->and($this->eventos)->toContain('uala.notificacion');
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET' && str_ends_with($r->url(), '/orders/uuid-orden-1'));

    // repetido: no extiende nada
    $vence = $pago->suscripcion->fresh()->fecha_vencimiento;
    $this->postJson('/api/webhooks/uala', ['uuid' => 'uuid-orden-1', 'status' => 'APPROVED'])->assertOk();
    expect($pago->suscripcion->fresh()->fecha_vencimiento->equalTo($vence))->toBeTrue();
});

it('un aviso de Ualá que dice APPROVED pero la orden real no lo está (o es de otro monto) no activa nada', function (string $estado, float $monto, int $status) {
    conUala();
    fakeUala($estado, $monto);
    $this->postJson('/api/checkout/uala', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40000], $this->h)->assertOk();

    $this->postJson('/api/webhooks/uala', ['uuid' => 'uuid-orden-1', 'status' => 'APPROVED'])->assertStatus($status);
    expect(Pago::latest('id')->first()->estado)->toBe('pendiente');
})->with([
    'pendiente en Ualá' => ['PENDING', 40000.0, 200],
    'rechazada' => ['REJECTED', 40000.0, 200],
    'monto distinto' => ['APPROVED', 100.0, 422],
]);

it('un aviso de Ualá de una orden desconocida no consulta ni activa nada', function () {
    conUala();
    Http::fake();
    $this->postJson('/api/webhooks/uala', ['uuid' => 'uuid-que-no-existe', 'status' => 'APPROVED'])->assertOk()->assertJson(['status' => 'sin cambios']);
    Http::assertNothingSent();
});

it('Ualá rechaza montos fuera de su rango sin llamar a la API', function () {
    conUala();
    config(['services.mercadopago.tasa_ars' => 1]); // oro = 40 ARS, menos que el mínimo de 100
    Http::fake();
    $this->postJson('/api/checkout/uala', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => 40], $this->h)->assertStatus(422);
    // solo la consulta de capacidad a Node (antes de cobrar); a Ualá no se le pide nada
    Http::assertNotSent(fn (HttpRequest $r) => ! str_contains($r->url(), '/api/capacidad'));
    expect(Pago::count())->toBe(0);
});
