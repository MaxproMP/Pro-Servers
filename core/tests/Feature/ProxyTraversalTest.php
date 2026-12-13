<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

// El proxy hacia Node nunca reenvía una ruta con ".." o caracteres codificados: el cliente HTTP colapsa "../" y el pedido
// saldría del prefijo (/api/server, /api/project, /api/curseforge) hacia /api/admin, /api/internal o /daemon con el secret.

beforeEach(function () {
    $this->mock(App\Services\AuditLogService::class)->shouldIgnoreMissing();
    config(['services.daemon.secret' => 'secreto-daemon', 'services.daemon.url' => 'http://node.test']);
    Http::fake(['*' => Http::response(['success' => true], 200)]);
    $this->h = tokenFirebase('uid-trav', 'trav@gmail.com');
    $this->postJson('/api/login', [], $this->h)->assertOk();
});

function noLlegaANode($respuesta): void
{
    expect($respuesta->status())->toBeIn([400, 404]);
    Http::assertNothingSent();
}

it('rechaza ../ hacia las rutas de administración de Node', function () {
    noLlegaANode($this->postJson('/api/server/../admin/freeze', ['uid' => 'otro', 'freeze' => true], $this->h));
    noLlegaANode($this->postJson('/api/project/../../daemon/server/destroy-forced', ['firebase_uid' => 'otro'], $this->h));
    noLlegaANode($this->getJson('/api/curseforge/../admin/telemetry', $this->h));
});

it('rechaza %2e%2e/ (puntos codificados)', function () {
    noLlegaANode($this->postJson('/api/server/%2e%2e/admin/freeze', ['uid' => 'otro', 'freeze' => true], $this->h));
    noLlegaANode($this->postJson('/api/server/%2E%2E/admin/global-broadcast', ['message' => 'x'], $this->h));
});

it('rechaza ..%2f (barra codificada)', function () {
    noLlegaANode($this->postJson('/api/server/..%2fadmin/freeze', ['uid' => 'otro', 'freeze' => true], $this->h));
    noLlegaANode($this->getJson('/api/project/..%2F..%2Fapi/internal/dueno', $this->h));
});

it('una ruta con caracteres codificados que pasa el comodín la corta el controlador con 400', function () {
    $this->getJson('/api/curseforge/search%2Fx', $this->h)->assertStatus(400);
    Http::assertNothingSent();
});

it('las rutas normales siguen llegando a Node', function () {
    $this->getJson('/api/curseforge/search?searchFilter=jei', $this->h)->assertOk();

    Http::assertSent(fn ($r) => str_starts_with($r->url(), 'http://node.test/api/curseforge/search'));
});
