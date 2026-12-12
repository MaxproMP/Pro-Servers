<?php

use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Plan;
use App\Models\Suscripcion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Pedido;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const WEBHOOK_VENTAS_SIN_LUGAR = 'https://discord.test/api/webhooks/7/secreto-del-webhook';

beforeEach(function () {
    $this->mock(App\Services\AuditLogService::class)->shouldIgnoreMissing();
    config(['services.daemon.secret' => 'secreto-daemon', 'services.daemon.url' => 'http://nodo.test', 'services.discord.ventas_webhook' => WEBHOOK_VENTAS_SIN_LUGAR]);
});

/** Node responde a la creación con el 503 dado; Discord acepta todo. */
function nodoSinLugarResponde(array $cuerpo, int $status = 503): void
{
    Http::fake([
        'nodo.test/*' => Http::response($cuerpo, $status),
        'discord.test/*' => Http::response(null, 204),
    ]);
}

const RESPUESTA_SIN_CAPACIDAD = ['success' => false, 'codigo' => 'sin_capacidad', 'message' => 'Sin capacidad disponible en el nodo en este momento. Probá más tarde o contactá a soporte.'];

/** Cuenta verificada con suscripción vigente; paga = con un pago del plan completado. */
function cuentaSinLugar(string $uid, string $plan, bool $paga, array $sub = []): array
{
    $h = tokenFirebase($uid, "{$uid}@test.com");
    test()->postJson('/api/login', [], $h)->assertOk();
    $c = Cliente::where('firebase_uid', $uid)->firstOrFail();
    $s = Suscripcion::create($sub + ['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', $plan)->value('id'), 'estado' => 'activa', 'ciclo_meses' => 1,
        'fecha_inicio' => now(), 'fecha_vencimiento' => now()->addMonth()]);
    if ($paga) {
        Pago::create(['suscripcion_id' => $s->id, 'monto' => 16.49, 'monto_ars' => 20000, 'pasarela_pago' => 'mercadopago', 'medio_pago' => 'no_definido',
            'transaccion_id' => 'PS-'.uniqid(), 'estado' => 'completado', 'concepto' => 'plan']);
    }

    return [$h, $c, $s];
}

$aDiscord = fn (Pedido $r) => str_starts_with($r->url(), 'https://discord.test/');

it('suscripción paga sin lugar: mensaje amable, un solo aviso a Discord y sin repetir en los reintentos', function () use ($aDiscord) {
    nodoSinLugarResponde(RESPUESTA_SIN_CAPACIDAD);
    [$h, $c, $s] = cuentaSinLugar('uid-paga', 'hierro', true);

    $this->postJson('/api/project/create', ['edition' => 'java'], $h)
        ->assertStatus(503)
        ->assertJson(['success' => false, 'codigo' => 'sin_capacidad', 'equipo_avisado' => true])
        ->assertJsonPath('message', fn (string $m) => str_contains($m, 'Ya le avisamos al equipo') && ! str_contains($m, 'nodo'));

    Http::assertSentCount(2); // Node + Discord
    Http::assertSent(fn (Pedido $r) => $aDiscord($r)
        && str_contains($r['content'], 'Sin lugar para desplegar')
        && str_contains($r['content'], 'Hierro')
        && str_contains($r['content'], 'PS-'.str_pad((string) $c->id, 6, '0', STR_PAD_LEFT))
        && str_contains($r['content'], '#'.$s->id)
        && str_contains($r['content'], 'crear')
        && ! str_contains($r['content'], '@test.com')
        && $r['allowed_mentions'] === ['parse' => []]);

    // el cliente reintenta: mismo mensaje, ningún aviso nuevo
    $this->postJson('/api/project/create', ['edition' => 'java'], $h)->assertStatus(503)->assertJson(['equipo_avisado' => true]);
    expect(collect(Http::recorded())->filter(fn ($par) => $aDiscord($par[0]))->count())->toBe(1);

    // pasado el plazo, si sigue sin lugar, se vuelve a avisar
    $this->travel(7)->hours();
    $this->postJson('/api/project/create', ['edition' => 'java'], $h)->assertStatus(503);
    expect(collect(Http::recorded())->filter(fn ($par) => $aDiscord($par[0]))->count())->toBe(2);
});

it('prueba gratis sin lugar: mensaje amable sin prometer contacto y sin aviso a Discord', function () use ($aDiscord) {
    nodoSinLugarResponde(RESPUESTA_SIN_CAPACIDAD);
    [$h] = cuentaSinLugar('uid-prueba-sl', 'redstone', false, ['trial_ends_at' => now()->addDays(5)]);

    $this->postJson('/api/project/create', ['edition' => 'java'], $h)
        ->assertStatus(503)
        ->assertJson(['codigo' => 'sin_capacidad', 'equipo_avisado' => false])
        ->assertJsonPath('message', fn (string $m) => str_contains($m, 'no tenemos lugar') && ! str_contains($m, 'avisamos'));

    Http::assertNotSent($aDiscord);
});

it('suscripción asignada sin pago (por staff) no avisa a Discord', function () use ($aDiscord) {
    nodoSinLugarResponde(RESPUESTA_SIN_CAPACIDAD);
    [$h] = cuentaSinLugar('uid-sin-pago', 'oro', false);

    $this->postJson('/api/project/create', ['edition' => 'java'], $h)->assertStatus(503)->assertJson(['equipo_avisado' => false]);

    Http::assertNotSent($aDiscord);
});

it('sin webhook configurado: no se promete aviso al equipo', function () use ($aDiscord) {
    config(['services.discord.ventas_webhook' => '']);
    nodoSinLugarResponde(RESPUESTA_SIN_CAPACIDAD);
    [$h] = cuentaSinLugar('uid-sin-webhook', 'hierro', true);

    $this->postJson('/api/project/create', ['edition' => 'java'], $h)
        ->assertStatus(503)
        ->assertJson(['equipo_avisado' => false])
        ->assertJsonPath('message', fn (string $m) => ! str_contains($m, 'avisamos'));

    Http::assertNotSent($aDiscord);
});

it('otros 503 del demonio pasan sin cambios y sin aviso', function () use ($aDiscord) {
    $otro = ['success' => false, 'codigo' => 'otro_motivo', 'message' => 'Mensaje original de Node.'];
    nodoSinLugarResponde($otro);
    [$h] = cuentaSinLugar('uid-otro-503', 'hierro', true);

    $this->postJson('/api/project/create', ['edition' => 'java'], $h)->assertStatus(503)->assertExactJson($otro);

    Http::assertNotSent($aDiscord);
});

it('una creación exitosa no cambia', function () use ($aDiscord) {
    nodoSinLugarResponde(['success' => true, 'server' => ['id' => 'srv-1']], 200);
    [$h] = cuentaSinLugar('uid-ok', 'hierro', true);

    $this->postJson('/api/project/create', ['edition' => 'java'], $h)->assertOk()->assertExactJson(['success' => true, 'server' => ['id' => 'srv-1']]);

    Http::assertNotSent($aDiscord);
});
