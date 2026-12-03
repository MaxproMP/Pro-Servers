<?php

use App\Models\Cliente;
use App\Models\Plan;
use App\Models\Suscripcion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->mock(App\Services\AuditLogService::class)->shouldIgnoreMissing();
    config(['services.daemon.secret' => 'secreto-daemon']);
    Http::fake(['*' => Http::response(['success' => true], 200)]);
});

/** Cuenta nueva con email verificado y, si se pide, una suscripción con las fechas dadas. */
function cuentaConSub(string $uid, ?string $plan = null, array $sub = []): array
{
    $h = tokenFirebase($uid, "{$uid}@test.com");
    test()->postJson('/api/login', [], $h)->assertOk();
    $c = Cliente::where('firebase_uid', $uid)->firstOrFail();
    if ($plan) {
        Suscripcion::create($sub + ['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', $plan)->value('id'), 'estado' => 'activa', 'ciclo_meses' => 1]);
    }

    return [$h, $c];
}

it('sin ninguna suscripción el despliegue responde 402 y no llama al demonio', function () {
    [$h] = cuentaConSub('uid-nada');

    $this->postJson('/api/project/create', ['edition' => 'java'], $h)
        ->assertStatus(402)->assertJson(['success' => false, 'codigo' => 'plan_requerido']);

    Http::assertNothingSent();
});

it('clonar también exige plan vigente', function () {
    [$h] = cuentaConSub('uid-clon');

    $this->postJson('/api/project/clone', ['serverId' => 'srv-x'], $h)->assertStatus(402);

    // (Laravel puede consultar a Node quién es el dueño de srv-x; lo que no puede pasar es que el clon llegue a desplegarse)
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/api/project/clone'));
});

it('una suscripción paga vencida (fecha pasada) responde 402 aunque siga en estado activa', function () {
    [$h] = cuentaConSub('uid-venc', 'hierro', ['fecha_inicio' => now()->subMonth(), 'fecha_vencimiento' => now()->subHour()]);

    $this->postJson('/api/project/create', ['edition' => 'java'], $h)->assertStatus(402);

    Http::assertNothingSent();
});

it('una prueba terminada responde 402 aunque no haya vencido la otra fecha', function () {
    [$h] = cuentaConSub('uid-trial-fin', 'cobre', ['trial_ends_at' => now()->subDay(), 'fecha_vencimiento' => now()->addDays(5)]);

    $this->postJson('/api/project/create', ['edition' => 'java'], $h)->assertStatus(402);
});

it('una suscripción en otro estado (pendiente, vencida, cancelada) no habilita el despliegue', function (string $estado) {
    [$h] = cuentaConSub('uid-'.$estado, 'oro', ['estado' => $estado, 'fecha_vencimiento' => now()->addMonth()]);

    $this->postJson('/api/project/create', ['edition' => 'java'], $h)->assertStatus(402);
})->with(['pendiente', 'vencida', 'cancelada', 'reemplazada']);

it('la prueba gratis sigue funcionando de punta a punta: se activa y permite desplegar con los límites del plan', function () {
    [$h] = cuentaConSub('uid-prueba');

    $this->postJson('/api/trial/start', ['plan_nombre' => 'redstone', 'confirma_condiciones' => true], $h)->assertCreated();
    $this->postJson('/api/project/create', ['edition' => 'java'], $h)->assertOk();

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/project/create')
        && $r['plan']['nombre'] === 'redstone' && $r['plan']['memoria_mb'] === 8192 && $r['plan']['servidores_max'] === 1);

    // a los 16 días la prueba terminó: ya no se despliega
    $this->travel(16)->days();
    $this->postJson('/api/project/create', ['edition' => 'java'], $h)->assertStatus(402);
});

it('con plan vigente envía los límites y el cupo de un servidor por suscripción', function (?string $vence) {
    [$h] = cuentaConSub('uid-ok', 'oro', ['fecha_vencimiento' => $vence ? now()->modify($vence) : null]);

    $this->postJson('/api/project/create', ['edition' => 'java'], $h)->assertOk();

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/project/create')
        && $r['plan']['nombre'] === 'oro' && $r['plan']['servidores_max'] === 1);
})->with(['fecha futura' => ['+1 month'], 'fecha nula (no vence)' => [null]]);

it('el cupo es el número de suscripciones vigentes: dos pagas, dos servidores; la vencida no suma', function () {
    [$h, $c] = cuentaConSub('uid-dos', 'hierro', ['fecha_vencimiento' => now()->addMonth()]);
    Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', 'oro')->value('id'), 'estado' => 'activa', 'ciclo_meses' => 1, 'fecha_vencimiento' => now()->addMonths(2)]);
    Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', 'cobre')->value('id'), 'estado' => 'activa', 'ciclo_meses' => 1, 'fecha_vencimiento' => now()->subDay()]);

    $this->postJson('/api/project/create', ['edition' => 'java'], $h)->assertOk();

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/project/create') && $r['plan']['servidores_max'] === 2 && $r['plan']['nombre'] === 'oro');
});

it('el navegador no puede inyectar el cupo ni los límites', function () {
    [$h] = cuentaConSub('uid-inyecta', 'redstone', ['fecha_vencimiento' => now()->addMonth()]);

    $this->postJson('/api/project/create', ['edition' => 'java', 'plan' => ['servidores_max' => 99, 'memoria_mb' => 999999]], $h)->assertOk();

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/project/create') && $r['plan']['servidores_max'] === 1 && $r['plan']['memoria_mb'] === 8192);
});

it('el staff tampoco despliega sin plan: se le asigna uno desde el Panel Admin como a cualquiera', function () {
    $h = tokenFirebase('uid-ceo', config('services.ceo_email'));
    $this->postJson('/api/login', [], $h)->assertOk();

    $this->postJson('/api/project/create', ['edition' => 'java'], $h)->assertStatus(402);
});

it('Suscripcion::vigentes respeta estado, fecha de vencimiento y fin de prueba; la fecha nula no vence', function () {
    [, $c] = cuentaConSub('uid-matriz');
    $plan = Plan::where('nombre', 'hierro')->value('id');
    $nueva = fn (array $a) => Suscripcion::create($a + ['cliente_id' => $c->id, 'plan_id' => $plan, 'estado' => 'activa', 'ciclo_meses' => 1])->id;

    $ok = [
        $nueva([]),                                                    // sin fechas
        $nueva(['fecha_vencimiento' => now()->addDay()]),              // paga vigente
        $nueva(['trial_ends_at' => now()->addDay(), 'fecha_vencimiento' => now()->addDay()]), // prueba vigente
        $nueva(['trial_ends_at' => now()->addDay()]),                  // prueba con fecha_vencimiento nula
    ];
    $no = [
        $nueva(['fecha_vencimiento' => now()->subSecond()]),           // paga vencida
        $nueva(['trial_ends_at' => now()->subSecond()]),               // prueba terminada
        $nueva(['fecha_vencimiento' => now()->addDay(), 'trial_ends_at' => now()->subDay()]),
        $nueva(['estado' => 'pendiente']),
        $nueva(['estado' => 'vencida', 'fecha_vencimiento' => now()->addDay()]),
    ];

    expect(Suscripcion::vigentes()->pluck('id')->sort()->values()->all())->toBe(collect($ok)->sort()->values()->all())
        ->and(Suscripcion::vigentes()->whereIn('id', $no)->count())->toBe(0)
        // pagas = vigentes sin prueba: una paga ya vencida no suma ingresos
        ->and(Suscripcion::pagas()->pluck('id')->sort()->values()->all())->toBe(collect([$ok[0], $ok[1]])->sort()->values()->all());
});

it('al desplegar manda la cuenta comercial del dueño (cliente y suscripción) para el registro en MongoDB; el navegador no la puede definir', function () {
    [$h, $c] = cuentaConSub('uid-cuenta', 'oro', ['fecha_vencimiento' => now()->addMonth()]);
    $subId = Suscripcion::where('cliente_id', $c->id)->value('id');

    // El navegador intenta mandar otra cuenta: se descarta y Laravel pone la de la sesión.
    $this->postJson('/api/project/create', ['edition' => 'java', 'cuenta' => ['cliente_id' => 999, 'suscripcion_id' => 999]], $h)->assertOk();

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/project/create')
        && $r['cuenta'] === ['cliente_id' => (int) $c->id, 'suscripcion_id' => (int) $subId]
        && ! str_contains(json_encode($r->data()), '@test.com')); // sin el correo del cliente
});

it('en las rutas que no despliegan, la cuenta que mande el navegador no llega al demonio', function () {
    [$h] = cuentaConSub('uid-cuenta2', 'oro', ['fecha_vencimiento' => now()->addMonth()]);

    $this->getJson('/api/project/check?cuenta[cliente_id]=999', $h);

    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/project/check') && str_contains($r->url(), 'cuenta'));
});
