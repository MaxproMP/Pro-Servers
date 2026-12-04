<?php

use App\Mail\ZonaHieloAvisoMail;
use App\Models\Cliente;
use App\Models\CreditoMineai;
use App\Models\Pago;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\TicketSoporte;
use App\Services\AuditLogService;
use App\Services\ZonaHielo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PedidoHttp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.daemon.secret' => 'secreto-daemon']);
    Carbon::setTestNow('2026-12-13 10:00:00'); // 07:00 en Buenos Aires
    Mail::fake();
    $this->eventos = [];
    $this->mock(AuditLogService::class, function ($m) {
        $m->shouldReceive('record')->andReturnUsing(function (string $evento, string $tipo, ?string $actor = null, ?string $srv = null, array $datos = []) {
            $this->eventos[] = [$evento, $srv, $datos];

            return new App\Models\AuditEvent();
        });
    });
    $this->congelados = [];
});

afterEach(fn () => Carbon::setTestNow());

/** Cliente sin plan (suscripción vencida), con un pago, un ticket y créditos: nada de eso se puede borrar. */
function clienteSuspendido(string $uid = 'uid-hielo'): Cliente
{
    test()->postJson('/api/login', [], tokenFirebase($uid, "{$uid}@test.com"))->assertOk();
    $c = Cliente::where('firebase_uid', $uid)->firstOrFail();
    $s = Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', 'hierro')->value('id'), 'estado' => 'vencida', 'ciclo_meses' => 1, 'fecha_vencimiento' => now()->subDays(20)]);
    Pago::create(['suscripcion_id' => $s->id, 'monto' => 9, 'pasarela_pago' => 'mercadopago', 'medio_pago' => 'tarjeta', 'estado' => 'aprobado', 'transaccion_id' => "PRO-{$uid}"]);
    TicketSoporte::create(['cliente_id' => $c->id, 'estado' => 'abierto']);
    CreditoMineai::create(['cliente_id' => $c->id, 'periodo_desde' => now()->subMonth(), 'cupo_usado' => 3]);

    return $c;
}

/** El demonio falso: lista de congelados, marca de avisos y eliminación. */
function demonioHielo(array $servidores): void
{
    Http::swap(new Illuminate\Http\Client\Factory()); // un segundo Http::fake no pisa al primero
    Http::fake(function (PedidoHttp $r) use ($servidores) {
        return match (true) {
            str_ends_with($r->url(), '/api/admin/zona-hielo') => Http::response(['success' => true, 'servidores' => $servidores]),
            str_ends_with($r->url(), '/api/admin/zona-hielo/aviso') => Http::response(['success' => true]),
            str_ends_with($r->url(), '/api/admin/zona-hielo/eliminar') => Http::response(['success' => true, 'entradas' => 4]),
            default => Http::response(['error' => 'no esperado'], 500),
        };
    });
}

/** Servidor congelado hace $dias días (fecha de Buenos Aires), con los avisos ya enviados. */
function srvHielo(int $dias, array $avisos = [], string $uid = 'uid-hielo'): array
{
    return ['id' => 'srv-h', 'name' => 'Mundo Hielo', 'dueno_uid' => $uid, 'cliente_id' => null,
        'frozenAt' => now()->setTimezone('America/Argentina/Buenos_Aires')->subDays($dias)->setTime(15, 0)->toIso8601String(), 'hieloAvisos' => $avisos];
}

function pedidosA(string $sufijo): array
{
    return Http::recorded(fn ($r) => str_ends_with($r->url(), $sufijo))->map(fn ($par) => $par[0]->data())->values()->all();
}

it('ZONA_HIELO_DIAS_RETENCION vale 10 por defecto y está documentada en .env.example', function () {
    expect(config('services.zona_hielo.dias_retencion'))->toBe(10)
        ->and(ZonaHielo::dias())->toBe(10)
        ->and(file_get_contents(base_path('.env.example')))->toContain('ZONA_HIELO_DIAS_RETENCION=10');
    config(['services.zona_hielo.dias_retencion' => 0]);
    expect(ZonaHielo::dias())->toBe(10); // valor inválido: se usa el de por defecto
});

it('el día 3 de suspensión manda el aviso con la fecha exacta de eliminación y el enlace al panel', function () {
    $c = clienteSuspendido();
    demonioHielo([srvHielo(3)]);

    $this->artisan('zonahielo:procesar')->assertSuccessful();

    // congelado el 10/12 → se elimina el 20/12, se descarga hasta el 19/12
    Mail::assertSent(ZonaHieloAvisoMail::class, fn ($m) => $m->hasTo($c->email) && ! $m->ultimo
        && $m->fechaEliminacion === '20/12/2026' && $m->disponibleHasta === '19/12/2026' && str_contains($m->panelUrl, 'index.html'));
    expect(pedidosA('/zona-hielo/aviso'))->toBe([['serverId' => 'srv-h', 'dia' => 3]])
        ->and(pedidosA('/zona-hielo/eliminar'))->toBe([]);
    $html = (new ZonaHieloAvisoMail('Ana', 'Mundo Hielo', '20/12/2026', '19/12/2026', false, ZonaHielo::PANEL_URL))->render();
    expect($html)->toContain('20/12/2026')->toContain(ZonaHielo::PANEL_URL)->not->toContain('Docker')->not->toContain('Azure');
});

it('el día 9 manda el segundo aviso con la fecha de mañana, una sola vez', function () {
    clienteSuspendido();
    demonioHielo([srvHielo(9, [3])]);

    $this->artisan('zonahielo:procesar')->assertSuccessful();

    Mail::assertSent(ZonaHieloAvisoMail::class, fn ($m) => $m->ultimo && $m->fechaEliminacion === '14/12/2026'); // mañana
    expect(pedidosA('/zona-hielo/aviso'))->toBe([['serverId' => 'srv-h', 'dia' => 9]]);

    // con los dos avisos ya enviados no se repite nada
    Mail::fake();
    demonioHielo([srvHielo(9, [3, 9])]);
    $this->artisan('zonahielo:procesar')->assertSuccessful();
    Mail::assertNothingSent();
});

it('el día 10 elimina solo los archivos: pagos, facturas, tickets, créditos y la cuenta quedan intactos', function () {
    $c = clienteSuspendido();
    $antes = [Pago::count(), Suscripcion::count(), TicketSoporte::count(), CreditoMineai::count(), Cliente::count()];
    demonioHielo([srvHielo(10, [3, 9])]);

    $this->artisan('zonahielo:procesar')->assertSuccessful();

    expect(pedidosA('/zona-hielo/eliminar'))->toBe([['serverId' => 'srv-h', 'dias' => 10]])
        ->and([Pago::count(), Suscripcion::count(), TicketSoporte::count(), CreditoMineai::count(), Cliente::count()])->toBe($antes)
        ->and($c->fresh()->trashed())->toBeFalse()
        ->and(Pago::first()->estado)->toBe('aprobado');
    $evento = collect($this->eventos)->firstWhere(0, 'zona_hielo.archivos_eliminados');
    expect($evento[1])->toBe('srv-h')->and($evento[2]['cliente_id'])->toBe($c->id)->and($evento[2]['dias_retencion'])->toBe(10);
    Mail::assertNothingSent();
});

it('antes del día 3 no hace nada; con plan activo o congelado por el staff tampoco', function () {
    $c = clienteSuspendido();
    demonioHielo([srvHielo(2)]);
    $this->artisan('zonahielo:procesar')->assertSuccessful();
    Mail::assertNothingSent();

    Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', 'hierro')->value('id'), 'estado' => 'activa', 'ciclo_meses' => 1]);
    demonioHielo([srvHielo(12)]);
    $this->artisan('zonahielo:procesar')->assertSuccessful();
    expect(pedidosA('/zona-hielo/eliminar'))->toBe([]);

    Suscripcion::where('estado', 'activa')->delete();
    $c->update(['estado' => 'congelado']);
    demonioHielo([srvHielo(12)]);
    $this->artisan('zonahielo:procesar')->assertSuccessful();
    expect(pedidosA('/zona-hielo/eliminar'))->toBe([]);
    Mail::assertNothingSent();
});

it('el borrado manual simula por defecto y solo elimina con --aplicar', function () {
    clienteSuspendido();
    demonioHielo([srvHielo(11, [3, 9])]);

    $this->artisan('zonahielo:eliminar')->expectsOutputToContain('SIMULACIÓN')->expectsOutputToContain('Se eliminarían: 1')->assertSuccessful();
    expect(pedidosA('/zona-hielo/eliminar'))->toBe([]);

    $this->artisan('zonahielo:eliminar', ['--servidor' => 'srv-h', '--aplicar' => true])->expectsOutputToContain('Eliminados: 1')->assertSuccessful();
    expect(pedidosA('/zona-hielo/eliminar'))->toBe([['serverId' => 'srv-h', 'dias' => 10]])
        ->and(collect($this->eventos)->pluck(0))->toContain('zona_hielo.archivos_eliminados');
});

it('el borrado manual no elimina antes del plazo', function () {
    clienteSuspendido();
    demonioHielo([srvHielo(5, [3])]);

    $this->artisan('zonahielo:eliminar', ['--aplicar' => true])->expectsOutputToContain('se elimina el 18/12/2026')->assertSuccessful();
    expect(pedidosA('/zona-hielo/eliminar'))->toBe([]);
});

it('descarga: solo el dueño; invitados y staff reciben 403 y el ZIP del dueño viaja en streaming', function () {
    $dueno = clienteSuspendido();
    $this->postJson('/api/login', [], tokenFirebase('uid-staff', 'staff@test.com'))->assertOk();
    Cliente::where('firebase_uid', 'uid-staff')->update(['role' => 'ceo']);
    Http::fake(function (PedidoHttp $r) {
        return match (true) {
            str_contains($r->url(), '/api/internal/dueno') => Http::response(['uid' => 'uid-hielo']),
            str_contains($r->url(), '/api/server/descarga') => Http::response('PK-zip-falso', 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => "attachment; filename*=UTF-8''Mundo-archivos.zip"]),
            default => Http::response([], 500),
        };
    });

    $this->getJson('/api/server/descarga?serverId=srv-h', tokenFirebase('uid-staff', 'staff@test.com'))->assertForbidden();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/server/descarga'));

    $res = $this->get('/api/server/descarga?serverId=srv-h', tokenFirebase('uid-hielo', 'uid-hielo@test.com'));
    $res->assertOk()->assertHeader('Content-Type', 'application/zip');
    expect($res->streamedContent())->toBe('PK-zip-falso');
    Http::assertSent(fn ($r) => str_contains($r->url(), '/api/server/descarga') && $r->hasHeader('x-retencion-dias', '10')
        && $r->hasHeader('x-staff-role', 'usuario') && $r->hasHeader('x-daemon-secret', 'secreto-daemon'));
});

it('descarga: después del plazo devuelve el 410 del demonio con su mensaje', function () {
    clienteSuspendido();
    Http::fake(function (PedidoHttp $r) {
        return str_contains($r->url(), '/api/internal/dueno')
            ? Http::response(['uid' => 'uid-hielo'])
            : Http::response(['success' => false, 'codigo' => 'plazo_vencido', 'error' => 'El plazo para descargar terminó y los archivos de este servidor se eliminaron.'], 410);
    });

    $this->getJson('/api/server/descarga?serverId=srv-h', tokenFirebase('uid-hielo', 'uid-hielo@test.com'))
        ->assertStatus(410)->assertJson(['codigo' => 'plazo_vencido']);
});
