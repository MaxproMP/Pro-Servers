<?php

use App\Models\Cliente;
use App\Models\CodigoRespaldo2fa;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->mock(AuditLogService::class)->shouldIgnoreMissing();
});

/** Cuenta nueva que activa el 2FA de verdad (setup + enable). Devuelve [cabeceras, cliente, secreto, códigos de respaldo]. */
function activar2fa(string $uid = 'uid-resp', ?int $authTime = null): array
{
    $h = tokenFirebase($uid, "$uid@gmail.com", true, $authTime ?? time());
    test()->postJson('/api/login', [], $h)->assertOk();
    $secret = test()->postJson('/api/2fa/setup', [], $h)->assertOk()->json('secret');
    $codigos = test()->postJson('/api/2fa/enable', ['code' => (new Google2FA())->getCurrentOtp($secret)], $h)
        ->assertOk()->json('codigos_respaldo');

    return [$h, Cliente::where('firebase_uid', $uid)->firstOrFail(), $secret, $codigos];
}

/** Otro inicio de sesión de la misma cuenta (auth_time distinto): arranca sin la verificación 2FA hecha. */
function nuevoLogin(Cliente $c, int $authTime, bool $emailVerificado = true): array
{
    return tokenFirebase($c->firebase_uid, $c->email, $emailVerificado, $authTime);
}

it('al activar el 2FA genera 10 códigos XXXX-XXXX distintos y guarda solo el hash', function () {
    [, $c, , $codigos] = activar2fa();

    expect($codigos)->toHaveCount(10)->and(array_unique($codigos))->toHaveCount(10);
    foreach ($codigos as $codigo) {
        expect($codigo)->toMatch('/^\d{4}-\d{4}$/');
    }

    $filas = CodigoRespaldo2fa::where('cliente_id', $c->id)->get();
    expect($filas)->toHaveCount(10);
    foreach ($filas as $fila) {
        $en_claro = collect($codigos)->first(fn ($cod) => Hash::check($cod, $fila->code_hash));
        expect($en_claro)->not->toBeNull()
            ->and($fila->code_hash)->not->toBe($en_claro)
            ->and($fila->used_at)->toBeNull()
            ->and($fila->created_at)->not->toBeNull();
    }
});

it('un código de respaldo sirve una sola vez y queda marcado con used_at', function () {
    [, $c, , $codigos] = activar2fa();

    $this->postJson('/api/2fa/verify', ['backup_code' => $codigos[0]], nuevoLogin($c, 1001))
        ->assertOk()->assertJsonPath('codigos_respaldo_restantes', 9);
    expect(CodigoRespaldo2fa::where('cliente_id', $c->id)->whereNotNull('used_at')->count())->toBe(1);

    $this->postJson('/api/2fa/verify', ['backup_code' => $codigos[0]], nuevoLogin($c, 1002))
        ->assertStatus(422)->assertJsonPath('error', 'Ese código de respaldo ya se usó.');
});

it('sirve con cualquier método de ingreso, sin depender de cómo se inició sesión', function () {
    [, $c, , $codigos] = activar2fa();

    // Ingreso por correo y contraseña (correo sin verificar) y luego por Google (verificado): en ambos entra con el código.
    $porCorreo = nuevoLogin($c, 2001, false);
    $this->postJson('/api/login', [], $porCorreo)->assertOk()->assertJsonPath('requires_2fa', true);
    $this->postJson('/api/2fa/verify', ['backup_code' => $codigos[1]], $porCorreo)->assertOk();
    $this->getJson('/api/2fa/status', $porCorreo)->assertOk();

    $porGoogle = nuevoLogin($c, 2002, true);
    $this->getJson('/api/2fa/status', $porGoogle)->assertStatus(403)->assertJsonPath('error', '2fa_required');
    $this->postJson('/api/2fa/verify', ['backup_code' => str_replace('-', ' ', $codigos[2])], $porGoogle)->assertOk();
    $this->getJson('/api/2fa/status', $porGoogle)->assertOk();
});

it('los fallos de códigos de respaldo y de la app comparten el bloqueo de 5 intentos y 15 minutos', function () {
    [, $c, , $codigos] = activar2fa();
    $h = nuevoLogin($c, 3001);

    foreach (range(1, 3) as $i) {
        $this->postJson('/api/2fa/verify', ['backup_code' => '0000-0000'], $h)->assertStatus(422);
    }
    foreach (range(1, 2) as $i) {
        $this->postJson('/api/2fa/verify', ['code' => '000000'], $h)->assertStatus(422);
    }

    // Bloqueada: ni un código de respaldo válido ni la app entran.
    $this->postJson('/api/2fa/verify', ['backup_code' => $codigos[0]], $h)
        ->assertStatus(429)->assertHeader('Retry-After');
    expect(CodigoRespaldo2fa::where('cliente_id', $c->id)->whereNotNull('used_at')->count())->toBe(0);

    $this->travel(16)->minutes();
    $this->postJson('/api/2fa/verify', ['backup_code' => $codigos[0]], $h)->assertOk();
});

it('regenerar exige un inicio de sesión de menos de 5 minutos', function () {
    [$h, , $secret] = activar2fa('uid-viejo', time() - 600);

    $this->postJson('/api/2fa/respaldo/regenerar', ['code' => (new Google2FA())->oathTotp($secret, (new Google2FA())->getTimestamp() + 1)], $h)
        ->assertStatus(403)->assertJsonPath('error', 'login_reciente_requerido');
    expect(CodigoRespaldo2fa::count())->toBe(10);
});

it('regenerar exige además un código actual de la app: ni uno incorrecto ni uno de respaldo sirven', function () {
    [$h, , , $codigos] = activar2fa('uid-reg');

    $this->postJson('/api/2fa/respaldo/regenerar', ['code' => '000000'], $h)->assertStatus(422);
    $this->postJson('/api/2fa/respaldo/regenerar', ['backup_code' => $codigos[0]], $h)->assertStatus(422);
    $this->postJson('/api/2fa/respaldo/regenerar', [], $h)->assertStatus(422);
    expect(CodigoRespaldo2fa::whereNotNull('used_at')->count())->toBe(0);
});

it('regenerar entrega 10 códigos nuevos e invalida todos los anteriores', function () {
    [$h, $c, $secret, $viejos] = activar2fa('uid-regen');
    $g = new Google2FA();

    $nuevos = $this->postJson('/api/2fa/respaldo/regenerar', ['code' => $g->oathTotp($secret, $g->getTimestamp() + 1)], $h)
        ->assertOk()->json('codigos_respaldo');

    expect($nuevos)->toHaveCount(10)->and(array_intersect($nuevos, $viejos))->toBe([]);
    expect(CodigoRespaldo2fa::where('cliente_id', $c->id)->count())->toBe(10);

    foreach ([$viejos[0], $viejos[9]] as $i => $viejo) {
        $this->postJson('/api/2fa/verify', ['backup_code' => $viejo], nuevoLogin($c, 4001 + $i))
            ->assertStatus(422)->assertJsonPath('error', 'Código de respaldo incorrecto.');
    }
    $this->postJson('/api/2fa/verify', ['backup_code' => $nuevos[0]], nuevoLogin($c, 4010))->assertOk();
});

it('los códigos en claro no se pueden volver a ver después de generados', function () {
    [$h, $c, , $codigos] = activar2fa('uid-oculto');

    $estado = $this->getJson('/api/2fa/status', $h)->assertOk()
        ->assertJsonPath('enabled', true)->assertJsonPath('codigos_respaldo_restantes', 10);
    expect($estado->json())->not->toHaveKey('codigos_respaldo');
    foreach ($codigos as $codigo) {
        expect($estado->getContent())->not->toContain($codigo);
    }

    // Ni siquiera el modelo los expone: el hash está oculto y el texto plano no existe en la base.
    $fila = CodigoRespaldo2fa::where('cliente_id', $c->id)->first();
    expect($fila->toArray())->not->toHaveKey('code_hash')
        ->and(CodigoRespaldo2fa::where('cliente_id', $c->id)->pluck('code_hash')->intersect($codigos))->toBeEmpty();
});

it('desactivar el 2FA borra los códigos de respaldo', function () {
    [, $c, , $codigos] = activar2fa('uid-baja');

    $h = nuevoLogin($c, 5001);
    $this->postJson('/api/2fa/verify', ['backup_code' => $codigos[3]], $h)->assertOk();
    $this->postJson('/api/2fa/disable', ['backup_code' => $codigos[4]], $h)->assertOk();

    expect(CodigoRespaldo2fa::where('cliente_id', $c->id)->count())->toBe(0)
        ->and(Cliente::find($c->id)->google2fa_secret)->toBeNull();
});
