<?php

use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Kreait\Laravel\Firebase\Facades\Firebase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->mock(AuditLogService::class)->shouldIgnoreMissing();
    config(['services.daemon.secret' => 'secreto-daemon']);
    Http::fake(['*' => Http::response(['success' => true, 'init_point' => 'https://mp.test/pay'], 200)]);
});

// --- C1/C2: proxy firmado, uid fuera del alcance del navegador ---

it('el proxy firma con el secret, declara rol y plan, y nunca reenvía el uid del navegador', function () {
    $h = tokenFirebase('uid-a', 'a@gmail.com');
    $this->postJson('/api/login', [], $h)->assertOk();
    conPlan('uid-a', 'oro');

    $this->postJson('/api/server/start', ['serverId' => 'srv-x', 'uid' => 'uid-victima'], $h)->assertOk();

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/server/start')
        && $r->hasHeader('x-daemon-secret', 'secreto-daemon')
        && $r->hasHeader('x-staff-role', 'usuario')
        && $r->hasHeader('x-plan', 'oro')
        && ! isset($r['uid']) && $r['serverId'] === 'srv-x');
});

it('sin secret configurado el proxy queda cerrado', function () {
    config(['services.daemon.secret' => '']);
    $h = tokenFirebase('uid-a', 'a@gmail.com');

    $this->postJson('/api/server/start', ['serverId' => 'srv-x'], $h)->assertStatus(503);
    Http::assertNothingSent();
});

it('el navegador no puede inyectar límites de plan en el despliegue', function () {
    $h = tokenFirebase('uid-a', 'a@gmail.com');
    $this->postJson('/api/login', [], $h)->assertOk();
    conPlan('uid-a', 'redstone');

    $this->postJson('/api/project/create', ['edition' => 'java', 'plan' => ['memoria_mb' => 999999]], $h)->assertOk();

    // El plan que llega a Node es el de SQL Server (redstone: 8 GB), nunca el que mandó el navegador.
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/project/create') && $r['plan']['nombre'] === 'redstone' && $r['plan']['memoria_mb'] === 8192);
});

it('desplegar exige email verificado', function () {
    $h = tokenFirebase('uid-nv', 'nv@gmail.com', false);

    $this->postJson('/api/project/create', ['edition' => 'java'], $h)->assertStatus(403);
    Http::assertNothingSent();
});

// --- A2: Mine AI con créditos (detalle en MineAiCreditosTest) ---

it('Mine AI sin plan ni créditos responde 402 y no llama al demonio ni al servicio de IA', function () {
    $h = tokenFirebase('uid-r', 'r@gmail.com');
    $this->postJson('/api/login', [], $h)->assertOk();
    \Illuminate\Support\Facades\Cache::put('srv:dueno:srv-r', 'uid-r', 60); // el demonio (simulado) dice que es el dueño

    $this->postJson('/api/server/mine-ai', ['serverId' => 'srv-r', 'vista' => '00000000-0000-4000-8000-000000000001'], $h)->assertStatus(402)->assertJsonPath('codigo', 'sin_creditos');
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/admin/server-log') || str_contains($r->url(), '/consultar'));
});

it('el gestor de archivos exige un plan con la función archivos y reenvía la subida cruda a Node', function () {
    Http::fake(['*' => Http::response(['success' => true])]);
    $h = tokenFirebase('uid-f', 'f@gmail.com');
    $this->postJson('/api/login', [], $h)->assertOk();
    $this->getJson('/api/files/list?serverId=srv-f', $h)->assertStatus(403);
    Http::assertNothingSent();

    conPlan('uid-f', 'redstone'); // el gestor de archivos ya viene en todos los planes con precio
    $this->getJson('/api/files/list?serverId=srv-f&path=plugins', $h)->assertOk();
    $this->call('POST', '/api/files/upload?serverId=srv-f&path=plugins&name=mod.jar', [], [], [], [
        'HTTP_AUTHORIZATION' => $h['Authorization'], 'CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json',
    ], "\x00\x01binario")->assertOk();
    $this->postJson('/api/files/exec', ['serverId' => 'srv-f'], $h)->assertNotFound();

    Http::assertSent(fn ($r) => str_contains($r->url(), '/api/files/list') && $r['path'] === 'plugins' && $r->hasHeader('x-daemon-secret')
        && $r->hasHeader('x-funciones', 'archivos,prueba'));
    Http::assertSent(fn ($r) => str_contains($r->url(), '/api/files/upload?serverId=srv-f&path=plugins&name=mod.jar') && $r->body() === "\x00\x01binario");
});

// --- A3: IDOR de perfiles ---

it('cada cuenta lee solo su propio perfil', function () {
    $hb = tokenFirebase('uid-b', 'b@gmail.com');
    $this->postJson('/api/login', [], $hb)->assertOk();
    $ha = tokenFirebase('uid-a', 'a@gmail.com');
    $this->postJson('/api/login', [], $ha)->assertOk();

    $this->getJson('/api/perfil/uid-a', $ha)->assertOk()->assertJson(['email' => 'a@gmail.com']);
    $this->getJson('/api/perfil/uid-b', $ha)->assertStatus(403);
    $this->getJson('/api/user/uid-b', $ha)->assertStatus(403);
});

it('el staff puede leer perfiles ajenos', function () {
    $hb = tokenFirebase('uid-b', 'b@gmail.com');
    $this->postJson('/api/login', [], $hb)->assertOk();
    $hs = tokenFirebase('uid-s', 's@gmail.com');
    $this->postJson('/api/login', [], $hs)->assertOk();
    Cliente::where('firebase_uid', 'uid-s')->update(['role' => 'admin']);

    $this->getJson('/api/perfil/uid-b', $hs)->assertOk()->assertJson(['email' => 'b@gmail.com']);
});

// --- Bug de checkout: el uid de Firebase llega al controlador ---

it('el checkout encuentra al cliente autenticado y registra el pago pendiente', function () {
    fakeMp();
    $h = tokenFirebase('uid-c', 'c@gmail.com');
    $this->postJson('/api/login', [], $h)->assertOk();

    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'hierro', 'ciclo_meses' => 3, 'monto_ars' => arsDe('hierro', (int) 3)], $h)->assertOk();

    $pago = Pago::firstOrFail();
    expect((float) $pago->monto)->toBe(\App\Support\Catalogo::precio('hierro', 3))->and($pago->estado)->toBe('pendiente');
});

it('la prueba gratis exige email verificado', function () {
    $h = tokenFirebase('uid-t', 't@gmail.com', false);
    $this->postJson('/api/trial/start', ['plan_nombre' => 'redstone', 'confirma_condiciones' => true], $h)->assertStatus(403);
    expect(Suscripcion::count())->toBe(0);
});

it('/api/me informa plan, verificación y acceso premium calculados en servidor', function () {
    $h = tokenFirebase('uid-me', 'me@gmail.com', false);
    $this->postJson('/api/login', [], $h)->assertOk();
    $this->getJson('/api/me', $h)->assertOk()->assertJson(['email_verified' => false, 'plan' => null, 'premium' => false, 'role' => 'usuario']);

    conPlan('uid-me', 'diamante');
    $this->getJson('/api/me', $h)->assertOk()->assertJson(['plan' => ['nombre' => 'diamante', 'max_jugadores' => 100], 'premium' => true, 'en_prueba' => false]);
});

// --- El 401 no revela el detalle del verificador de tokens ---

it('un token inválido devuelve un 401 genérico, sin el detalle del verificador ni el token', function () {
    $auth = new class {
        public function verifyIdToken(string $jwt): never
        {
            throw new \RuntimeException("The value '{$jwt}' is not a verified ID token: firma inválida");
        }
    };
    Firebase::swap(new class($auth) {
        public function __construct(private object $a) {}
        public function auth(): object { return $this->a; }
    });

    $r = $this->getJson('/api/admin/stats', ['Authorization' => 'Bearer token-secreto-123'])
        ->assertStatus(401)
        ->assertExactJson(['error' => 'Invalid Firebase token']);

    expect($r->getContent())->not->toContain('token-secreto-123')->not->toContain('verified');
});
