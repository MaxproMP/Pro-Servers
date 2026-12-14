<?php

use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Services\ActivadorPagos;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.daemon.secret' => 'secreto-daemon', 'services.suscripciones.gracia_dias' => 3]);
    $this->eventos = [];
    $this->mock(AuditLogService::class, function ($m) {
        $m->shouldReceive('record')->andReturnUsing(function (string $evento) {
            $this->eventos[] = $evento;

            return new App\Models\AuditEvent();
        });
    });
    Http::fake(['*' => Http::response(['success' => true, 'afectados' => 1, 'errores' => []], 200)]);
});

/** Cliente con firebase_uid y una suscripción con las fechas dadas. */
function clienteConSub(string $uid, array $sub = [], string $plan = 'hierro'): array
{
    test()->postJson('/api/login', [], tokenFirebase($uid, "{$uid}@test.com"))->assertOk();
    $c = Cliente::where('firebase_uid', $uid)->firstOrFail();
    $c->update(['plan_activo' => $plan]);
    $s = Suscripcion::create($sub + ['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', $plan)->value('id'), 'estado' => 'activa', 'ciclo_meses' => 1]);

    return [$c, $s];
}

/** Reemplaza la respuesta del demonio (un segundo Http::fake no pisa al primero: gana el primer stub que coincide). */
function nodoResponde(int $status, array $json): void
{
    Http::swap(new Illuminate\Http\Client\Factory());
    Http::fake(['*' => Http::response($json, $status)]);
}

function freezesEnviados(): array
{
    return Http::recorded(fn ($req) => str_ends_with($req->url(), '/api/admin/freeze'))
        ->map(fn ($par) => [$par[0]['uid'], $par[0]['freeze']])->values()->all();
}

it('una suscripción vencida fuera de la gracia pasa a vencida, congela sus servidores y queda en auditoría', function () {
    [$c, $s] = clienteConSub('uid-v', ['fecha_vencimiento' => now()->subDays(10)]);

    $this->artisan('suscripciones:vencer')->assertSuccessful();

    expect($s->fresh()->estado)->toBe('vencida')
        ->and($c->fresh()->plan_activo)->toBe('ninguno')
        ->and(freezesEnviados())->toBe([['uid-v', true]])
        ->and($this->eventos)->toContain('billing.subscription.expired', 'billing.servers.frozen_by_expiry');
    // la señal que usa el demonio: el uid del dueño y el secreto compartido
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/admin/freeze') && $r->hasHeader('x-daemon-secret', 'secreto-daemon'));
});

it('una prueba gratis terminada también vence y congela', function () {
    [, $s] = clienteConSub('uid-t', ['trial_ends_at' => now()->subDays(20), 'fecha_vencimiento' => now()->subDays(20)], 'cobre');

    $this->artisan('suscripciones:vencer')->assertSuccessful();

    expect($s->fresh()->estado)->toBe('vencida')->and(freezesEnviados())->toBe([['uid-t', true]]);
});

it('dentro del período de gracia no se congela ni se cambia nada', function () {
    [, $s] = clienteConSub('uid-g', ['fecha_vencimiento' => now()->subDays(2)]);

    $this->artisan('suscripciones:vencer')->assertSuccessful();

    expect($s->fresh()->estado)->toBe('activa');
    Http::assertNothingSent();
    // pasada la gracia (3 días) sí
    $this->travel(2)->days();
    $this->artisan('suscripciones:vencer')->assertSuccessful();
    expect($s->fresh()->estado)->toBe('vencida');
});

it('la gracia sale de SUSCRIPCION_GRACIA_DIAS: con 0 vence apenas pasa la fecha', function () {
    config(['services.suscripciones.gracia_dias' => 0]);
    [, $s] = clienteConSub('uid-g0', ['fecha_vencimiento' => now()->subMinute()]);

    $this->artisan('suscripciones:vencer')->assertSuccessful();

    expect($s->fresh()->estado)->toBe('vencida');
});

it('una suscripción vigente no se toca', function () {
    [$c, $s] = clienteConSub('uid-ok', ['fecha_vencimiento' => now()->addDays(20)]);

    $this->artisan('suscripciones:vencer')->assertSuccessful();

    expect($s->fresh()->estado)->toBe('activa')->and($c->fresh()->plan_activo)->toBe('hierro');
    Http::assertNothingSent();
});

it('una suscripción sin fecha de vencimiento no se congela por error', function () {
    [, $s] = clienteConSub('uid-nula', []);
    [, $p] = clienteConSub('uid-prueba-sin-fecha', ['trial_ends_at' => now()->addDays(3)], 'cobre');

    $this->artisan('suscripciones:vencer')->assertSuccessful();

    expect($s->fresh()->estado)->toBe('activa')->and($p->fresh()->estado)->toBe('activa');
    Http::assertNothingSent();
});

it('es idempotente: correrlo dos veces da lo mismo y congela una sola vez', function () {
    [, $s] = clienteConSub('uid-i', ['fecha_vencimiento' => now()->subDays(10)]);

    $this->artisan('suscripciones:vencer')->assertSuccessful();
    $this->artisan('suscripciones:vencer')->assertSuccessful();

    expect($s->fresh()->estado)->toBe('vencida')
        ->and(freezesEnviados())->toBe([['uid-i', true]])
        ->and(array_count_values($this->eventos)['billing.subscription.expired'])->toBe(1);
});

it('un cliente con otra suscripción vigente conserva sus servidores: solo se vence la vieja', function () {
    [$c, $vieja] = clienteConSub('uid-dos', ['fecha_vencimiento' => now()->subDays(10)]);
    $nueva = Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', 'oro')->value('id'), 'estado' => 'activa', 'ciclo_meses' => 1, 'fecha_vencimiento' => now()->addDays(20)]);
    $c->update(['plan_activo' => 'oro']);

    $this->artisan('suscripciones:vencer')->assertSuccessful();

    expect($vieja->fresh()->estado)->toBe('vencida')->and($nueva->fresh()->estado)->toBe('activa')
        ->and($c->fresh()->plan_activo)->toBe('oro');
    Http::assertNothingSent();
});

it('un cliente con otra suscripción todavía en gracia no se congela hasta que ésta también venza', function () {
    [$c, $vieja] = clienteConSub('uid-gracia2', ['fecha_vencimiento' => now()->subDays(10)]);
    $enGracia = Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', 'oro')->value('id'), 'estado' => 'activa', 'ciclo_meses' => 1, 'fecha_vencimiento' => now()->subDay()]);

    $this->artisan('suscripciones:vencer')->assertSuccessful();

    expect($vieja->fresh()->estado)->toBe('vencida')->and($enGracia->fresh()->estado)->toBe('activa');
    Http::assertNothingSent();

    $this->travel(5)->days();
    $this->artisan('suscripciones:vencer')->assertSuccessful();
    expect($enGracia->fresh()->estado)->toBe('vencida')->and(freezesEnviados())->toBe([['uid-gracia2', true]]);
});

it('varias suscripciones vencidas del mismo cliente congelan una sola vez', function () {
    [$c] = clienteConSub('uid-multi', ['fecha_vencimiento' => now()->subDays(10)]);
    Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', 'oro')->value('id'), 'estado' => 'activa', 'ciclo_meses' => 1, 'fecha_vencimiento' => now()->subDays(30)]);

    $this->artisan('suscripciones:vencer')->assertSuccessful();

    expect(Suscripcion::where('estado', 'vencida')->count())->toBe(2)->and(freezesEnviados())->toBe([['uid-multi', true]]);
});

it('si el demonio no responde, la suscripción no se marca y la próxima corrida lo reintenta', function () {
    [, $s] = clienteConSub('uid-caido', ['fecha_vencimiento' => now()->subDays(10)]);
    nodoResponde(500, ['error' => 'x']);

    $this->artisan('suscripciones:vencer')->assertFailed();
    expect($s->fresh()->estado)->toBe('activa')->and($this->eventos)->toContain('billing.servers.freeze_failed');

    nodoResponde(200, ['success' => true, 'afectados' => 1]);
    $this->artisan('suscripciones:vencer')->assertSuccessful();
    expect($s->fresh()->estado)->toBe('vencida');
});

it('si el demonio contesta pero no pudo detener algún contenedor, se reintenta', function () {
    [, $s] = clienteConSub('uid-parcial', ['fecha_vencimiento' => now()->subDays(10)]);
    nodoResponde(200, ['success' => false, 'afectados' => 1, 'errores' => ['mc-x: boom']]);

    $this->artisan('suscripciones:vencer')->assertFailed();

    expect($s->fresh()->estado)->toBe('activa');
});

it('--dry-run cuenta lo que haría sin cambiar nada ni llamar al demonio', function () {
    [, $s] = clienteConSub('uid-dry', ['fecha_vencimiento' => now()->subDays(10)]);

    $this->artisan('suscripciones:vencer --dry-run')->expectsOutputToContain('Vencidas: 1')->assertSuccessful();

    expect($s->fresh()->estado)->toBe('activa');
    Http::assertNothingSent();
});

it('una caída de la auditoría (MongoDB) no impide vencer', function () {
    $this->mock(AuditLogService::class, fn ($m) => $m->shouldReceive('record')->andThrow(new RuntimeException('mongo caído')));
    [, $s] = clienteConSub('uid-mongo', ['fecha_vencimiento' => now()->subDays(10)]);

    $this->artisan('suscripciones:vencer')->assertSuccessful();

    expect($s->fresh()->estado)->toBe('vencida');
});

it('está programado todos los días a las 03:00 hora de Argentina', function () {
    Artisan::call('schedule:list');
    $salida = Artisan::output();

    expect($salida)->toContain('suscripciones:vencer');
    $evento = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'suscripciones:vencer'));
    expect($evento->expression)->toBe('0 3 * * *')->and((string) $evento->timezone)->toBe('America/Argentina/Buenos_Aires')->and($evento->withoutOverlapping)->toBeTrue();
});

// --- Renovar después de vencer: los servidores congelados vuelven ---

it('quien paga después de vencer recupera sus servidores', function () {
    Mail::fake();
    [$c, $vieja] = clienteConSub('uid-paga', ['fecha_vencimiento' => now()->subDays(10)]);
    $this->artisan('suscripciones:vencer')->assertSuccessful();
    $nueva = Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', 'hierro')->value('id'), 'estado' => 'pendiente', 'ciclo_meses' => 1]);
    $pago = Pago::create(['suscripcion_id' => $nueva->id, 'monto' => 9, 'pasarela_pago' => 'mercadopago', 'medio_pago' => 'tarjeta', 'estado' => 'pendiente', 'transaccion_id' => 'PRO-RENUEVA']);

    app(ActivadorPagos::class)->completar($pago);

    expect(freezesEnviados())->toBe([['uid-paga', true], ['uid-paga', false]])
        ->and($nueva->fresh()->estado)->toBe('activa')
        ->and($vieja->fresh()->estado)->toBe('reemplazada'); // ya no pide reanudar en pagos futuros
});

it('un pago de quien nunca venció no enciende ningún servidor', function () {
    Mail::fake();
    [$c] = clienteConSub('uid-normal', ['fecha_vencimiento' => now()->addDays(5)]);
    $nueva = Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', 'oro')->value('id'), 'estado' => 'pendiente', 'ciclo_meses' => 1]);
    $pago = Pago::create(['suscripcion_id' => $nueva->id, 'monto' => 15, 'pasarela_pago' => 'mercadopago', 'medio_pago' => 'tarjeta', 'estado' => 'pendiente', 'transaccion_id' => 'PRO-NORMAL']);

    app(ActivadorPagos::class)->completar($pago);

    expect(freezesEnviados())->toBe([]);
});

it('si la cuenta está en Zona de Hielo por decisión del staff, pagar no la descongela', function () {
    Mail::fake();
    [$c] = clienteConSub('uid-hielo', ['fecha_vencimiento' => now()->subDays(10)]);
    $this->artisan('suscripciones:vencer')->assertSuccessful();
    $c->update(['estado' => 'congelado']);
    $nueva = Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', 'hierro')->value('id'), 'estado' => 'pendiente', 'ciclo_meses' => 1]);
    $pago = Pago::create(['suscripcion_id' => $nueva->id, 'monto' => 9, 'pasarela_pago' => 'mercadopago', 'medio_pago' => 'tarjeta', 'estado' => 'pendiente', 'transaccion_id' => 'PRO-HIELO']);

    app(ActivadorPagos::class)->completar($pago);

    expect(freezesEnviados())->toBe([['uid-hielo', true]]); // solo el del vencimiento
});

it('el Panel Admin revive una suscripción vencida: fecha nueva, servidores encendidos y vigente de nuevo', function () {
    [$c, $s] = clienteConSub('uid-admin', ['fecha_vencimiento' => now()->subDays(10)]);
    $this->artisan('suscripciones:vencer')->assertSuccessful();
    $hceo = tokenFirebase('uid-ceo', config('services.ceo_email'));
    $this->postJson('/api/login', [], $hceo)->assertOk();

    $this->postJson("/api/admin/clients/{$c->id}/plan", ['plan_id' => Plan::where('nombre', 'oro')->value('id')], $hceo)->assertOk();

    $s = $s->fresh();
    expect($s->estado)->toBe('activa')->and($s->fecha_vencimiento->isFuture())->toBeTrue()
        ->and(Suscripcion::vigentes()->whereKey($s->id)->exists())->toBeTrue()
        ->and(freezesEnviados())->toBe([['uid-admin', true], ['uid-admin', false]]);
});

it('el Panel Admin asigna plan a una suscripción pendiente sin vencimiento aunque ciclo_meses llegue como texto (SQL Server)', function () {
    [$c, $s] = clienteConSub('uid-pend', ['estado' => 'pendiente']);
    // SQL Server devuelve los enteros como texto y el modelo no los convierte: se reproduce al leer.
    Suscripcion::retrieved(fn (Suscripcion $m) => $m->setRawAttributes(['ciclo_meses' => (string) $m->getAttributes()['ciclo_meses']] + $m->getAttributes(), true));
    $hceo = tokenFirebase('uid-ceo', config('services.ceo_email'));
    $this->postJson('/api/login', [], $hceo)->assertOk();

    $this->postJson("/api/admin/clients/{$c->id}/plan", ['plan_id' => Plan::where('nombre', 'oro')->value('id')], $hceo)->assertOk();

    $s = $s->fresh();
    expect($s->estado)->toBe('activa')->and($s->fecha_vencimiento->isFuture())->toBeTrue()
        ->and($s->fecha_vencimiento->lte(now()->addMonth()->addMinute()))->toBeTrue();
});

it('compensar una prueba extiende también su fin de prueba, para que tenga efecto', function () {
    [$c, $s] = clienteConSub('uid-comp', ['trial_ends_at' => now()->addDay(), 'fecha_vencimiento' => now()->addDay()], 'cobre');
    $hceo = tokenFirebase('uid-ceo', config('services.ceo_email'));
    $this->postJson('/api/login', [], $hceo)->assertOk();

    $this->postJson("/api/admin/clients/{$c->id}/compensate", ['horas' => 48], $hceo)->assertOk();

    expect($s->fresh()->trial_ends_at->gt(now()->addDays(2)))->toBeTrue()
        ->and($s->fresh()->fecha_vencimiento->gt(now()->addDays(2)))->toBeTrue();
});

it('reintenta congelar un reembolso pendiente hasta que el demonio confirma, y después no repite', function () {
    [$c, $s] = clienteConSub('uid-r', ['estado' => 'reembolsada', 'fecha_vencimiento' => now(), 'congelar_pendiente_desde' => now()->subHour()]);

    nodoResponde(500, ['success' => false]);
    $this->artisan('suscripciones:vencer')->assertFailed();
    expect($s->fresh()->congelar_pendiente_desde)->not->toBeNull()
        ->and($s->fresh()->estado)->toBe('reembolsada')
        ->and($this->eventos)->toContain('billing.servers.freeze_failed');

    nodoResponde(200, ['success' => true, 'afectados' => 1, 'errores' => []]);
    $this->artisan('suscripciones:vencer')->assertSuccessful();
    expect($s->fresh()->congelar_pendiente_desde)->toBeNull()
        ->and(freezesEnviados())->toBe([['uid-r', true]])
        ->and($this->eventos)->toContain('billing.servers.frozen_by_refund');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/admin/freeze') && $r['motivo'] === 'reembolso');

    nodoResponde(200, ['success' => true]);
    $this->artisan('suscripciones:vencer')->assertSuccessful();
    Http::assertNothingSent(); // idempotente: sin pendientes no vuelve a llamar
});

it('un reembolso de quien conserva otra suscripción vigente no congela y limpia la marca', function () {
    [$c, $s] = clienteConSub('uid-r2', ['estado' => 'reembolsada', 'fecha_vencimiento' => now(), 'congelar_pendiente_desde' => now()]);
    Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => $s->plan_id, 'estado' => 'activa', 'ciclo_meses' => 1, 'fecha_vencimiento' => now()->addMonth()]);

    $this->artisan('suscripciones:vencer')->assertSuccessful();

    expect($s->fresh()->congelar_pendiente_desde)->toBeNull();
    Http::assertNothingSent();
});

it('el simulacro lista los reembolsos pendientes sin llamar al demonio', function () {
    [, $s] = clienteConSub('uid-r3', ['estado' => 'reembolsada', 'fecha_vencimiento' => now(), 'congelar_pendiente_desde' => now()]);

    $this->artisan('suscripciones:vencer --dry-run')->expectsOutputToContain('reembolso pendiente de congelar')->assertSuccessful();

    expect($s->fresh()->congelar_pendiente_desde)->not->toBeNull();
    Http::assertNothingSent();
});

it('reintenta el descongelado por reembolso que falló al volver a pagar, hasta que el demonio responde', function () {
    [$c, $nueva] = clienteConSub('uid-d', ['fecha_vencimiento' => now()->addMonth()]);
    $vieja = Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => $nueva->plan_id, 'estado' => 'reembolsada', 'ciclo_meses' => 1, 'fecha_vencimiento' => now()->subDay(), 'descongelar_pendiente_desde' => now()->subHour()]);

    nodoResponde(500, ['success' => false]);
    $this->artisan('suscripciones:vencer')->assertFailed();
    expect($vieja->fresh()->descongelar_pendiente_desde)->not->toBeNull()
        ->and($this->eventos)->toContain('billing.servers.unfreeze_failed');

    nodoResponde(200, ['success' => true, 'afectados' => 1, 'errores' => []]);
    $this->artisan('suscripciones:vencer')->assertSuccessful();
    expect($vieja->fresh()->descongelar_pendiente_desde)->toBeNull()
        ->and(freezesEnviados())->toBe([['uid-d', false]])
        ->and($this->eventos)->toContain('billing.servers.unfrozen_after_refund');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/admin/freeze') && $r['motivo'] === 'reembolso');
});

it('si ya no quedan servidores que descongelar, la marca se borra sin error', function () {
    [$c, $nueva] = clienteConSub('uid-d2', ['fecha_vencimiento' => now()->addMonth()]);
    $vieja = Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => $nueva->plan_id, 'estado' => 'reembolsada', 'ciclo_meses' => 1, 'descongelar_pendiente_desde' => now()]);
    nodoResponde(200, ['success' => true, 'afectados' => 0, 'errores' => []]);

    $this->artisan('suscripciones:vencer')->assertSuccessful();

    expect($vieja->fresh()->descongelar_pendiente_desde)->toBeNull();
});

it('un descongelado pendiente que ya no corresponde (sin plan vigente) se borra sin llamar al demonio', function () {
    [$c, $s] = clienteConSub('uid-d3', ['estado' => 'reembolsada', 'fecha_vencimiento' => now()->subDay(), 'descongelar_pendiente_desde' => now()]);

    $this->artisan('suscripciones:vencer')->assertSuccessful();

    expect($s->fresh()->descongelar_pendiente_desde)->toBeNull();
    Http::assertNothingSent();
});

it('el simulacro lista los descongelados pendientes sin llamar al demonio', function () {
    [$c, $nueva] = clienteConSub('uid-d4', ['fecha_vencimiento' => now()->addMonth()]);
    $vieja = Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => $nueva->plan_id, 'estado' => 'reembolsada', 'ciclo_meses' => 1, 'descongelar_pendiente_desde' => now()]);

    $this->artisan('suscripciones:vencer --dry-run')->expectsOutputToContain('reembolso pendiente de descongelar')->assertSuccessful();

    expect($vieja->fresh()->descongelar_pendiente_desde)->not->toBeNull();
    Http::assertNothingSent();
});
