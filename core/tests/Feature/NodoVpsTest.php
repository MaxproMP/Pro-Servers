<?php

use App\Services\AuditLogService;
use App\Services\NodeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

// Demonio Node en la VPS: URL configurable (NODE_URL) y 503 claro cuando no responde.

beforeEach(function () {
    $this->mock(AuditLogService::class)->shouldIgnoreMissing();
    config(['services.daemon.secret' => 'secreto-daemon', 'services.daemon.url' => 'http://100.74.32.58:3000']);
});

it('el proxy y el cliente interno llaman al demonio en NODE_URL', function () {
    Http::fake(['*' => Http::response(['success' => true, 'exists' => false, 'servers' => []], 200)]);
    $h = tokenFirebase('uid-a', 'a@gmail.com');
    $this->postJson('/api/login', [], $h)->assertOk();
    conPlan('uid-a', 'oro');

    $this->postJson('/api/server/start', ['serverId' => 'srv-x'], $h)->assertOk();
    app(NodeClient::class)->get('/api/internal/dueno', ['serverId' => 'srv-x']);

    Http::assertSent(fn ($r) => $r->url() === 'http://100.74.32.58:3000/api/server/start');
    Http::assertSent(fn ($r) => str_starts_with($r->url(), 'http://100.74.32.58:3000/api/internal/dueno'));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'minecraft-panel-backend'));
});

it('si el demonio no responde, el proxy devuelve 503 con un mensaje claro (no 500)', function () {
    $h = tokenFirebase('uid-a', 'a@gmail.com');
    $this->postJson('/api/login', [], $h)->assertOk();
    conPlan('uid-a', 'redstone');
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect'));

    $this->postJson('/api/project/create', ['edition' => 'java', 'software' => 'paper', 'version' => 'LATEST', 'projectName' => 'Mi server'], $h)
        ->assertStatus(503)
        ->assertJson(['success' => false, 'codigo' => 'nodo_no_disponible', 'message' => NodeClient::NO_DISPONIBLE])
        ->assertJsonMissingPath('exception');
});

it('si el demonio no responde, el cliente interno devuelve 503 sin lanzar', function () {
    Http::fake(fn () => throw new ConnectionException('timeout'));

    $r = app(NodeClient::class)->post('/api/admin/freeze', ['uid' => 'uid-a']);

    expect($r['ok'])->toBeFalse()
        ->and($r['status'])->toBe(503)
        ->and($r['data']['codigo'])->toBe('nodo_no_disponible');
});

it('el despliegue de Redstone manda al demonio el heap de 6 GB del catálogo', function () {
    Http::fake(['*' => Http::response(['success' => true], 200)]);
    $h = tokenFirebase('uid-r', 'r@gmail.com');
    $this->postJson('/api/login', [], $h)->assertOk();
    conPlan('uid-r', 'redstone');

    $this->postJson('/api/project/create', ['edition' => 'java', 'plan' => ['heap_mb' => 99999]], $h)->assertOk();

    // heap_mb sale de config/planes.php, nunca del navegador; un plan sin heap_mb manda null (Node usa el 80 %).
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/project/create') && $r['plan']['heap_mb'] === 6144);
    expect(config('planes.redstone.memoria_mb'))->toBe(7168)
        ->and(config('planes.ghost-warrior.heap_mb'))->toBeNull();
});

it('ServerProvisionController ya no existe (creaba contenedores por fuera del demonio)', function () {
    expect(class_exists(\App\Http\Controllers\ServerProvisionController::class))->toBeFalse()
        ->and(file_exists(app_path('Http/Controllers/ServerProvisionController.php')))->toBeFalse();
});
