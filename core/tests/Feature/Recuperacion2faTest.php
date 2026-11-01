<?php

use App\Mail\Recuperacion2faMail;
use App\Mail\RecoveryMail;
use App\Mail\SecurityAlertMail;
use App\Models\Cliente;
use App\Models\CodigoRespaldo2fa;
use App\Models\Recuperacion2fa;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    // MongoDB no existe en la suite: la auditoría se simula y se anota cada evento para poder comprobarlo.
    $this->eventos = [];
    $eventos = &$this->eventos;
    $this->mock(AuditLogService::class)->shouldReceive('record')->andReturnUsing(function ($evento, $tipo, $actor, $server, $payload) use (&$eventos) {
        $eventos[] = [$evento, $tipo, $payload];

        return new \App\Models\AuditEvent();
    });
});

/** Cuenta con 2FA activo (setup + enable reales) y 10 códigos de respaldo. Devuelve [cliente, secreto]. */
function cuentaConDosPasos(string $uid = 'uid-rec', int $authTime = 100): array
{
    $h = tokenFirebase($uid, "$uid@gmail.com", true, $authTime);
    test()->postJson('/api/login', [], $h)->assertOk();
    $secret = test()->postJson('/api/2fa/setup', [], $h)->assertOk()->json('secret');
    test()->postJson('/api/2fa/enable', ['code' => (new Google2FA())->getCurrentOtp($secret)], $h)->assertOk();

    return [Cliente::where('firebase_uid', $uid)->firstOrFail(), $secret];
}

/** Staff real (rol soporte/admin) para llamar al panel con el middleware de Firebase activo. */
function staff(string $rol = 'soporte'): array
{
    static $n = 0;
    $n++;
    $c = Cliente::create(['firebase_uid' => "staff-$n", 'email' => "staff$n@test.com", 'username' => "staff$n", 'nombre' => "Staff$n", 'password' => 'x', 'role' => $rol, 'plan_activo' => 'ninguno']);

    return [$c, tokenFirebase("staff-$n", "staff$n@test.com", true, time())];
}

/** El token en claro que viajó en el correo (solo existe ahí: en la base queda el hash). */
function tokenDelCorreo(): string
{
    $token = null;
    Mail::assertSent(Recuperacion2faMail::class, function ($m) use (&$token) {
        $token = substr($m->enlace, strpos($m->enlace, '#recuperar2fa=') + strlen('#recuperar2fa='));

        return true;
    });

    return $token;
}

function enviarEnlaceComoSoporte(Cliente $c): string
{
    [, $h] = staff();
    test()->postJson("/api/admin/clients/{$c->id}/recovery", ['mode' => 'enviar_enlace_2fa'], $h)->assertOk();

    return tokenDelCorreo();
}

it('el operador no puede desactivar el 2FA: ni reset_2fa ni full_recovery, y el intento queda auditado', function (string $modo) {
    [$cliente] = cuentaConDosPasos();
    $secreto = $cliente->google2fa_secret;
    [, $h] = staff('admin');

    $this->postJson("/api/admin/clients/{$cliente->id}/recovery", ['mode' => $modo], $h)
        ->assertForbidden()->assertJsonPath('error', fn ($e) => str_contains($e, 'no puede desactivar el 2FA'));

    expect($cliente->fresh()->google2fa_secret)->toBe($secreto)
        ->and(CodigoRespaldo2fa::where('cliente_id', $cliente->id)->count())->toBe(10)
        ->and(collect($this->eventos)->pluck(0))->toContain('admin.recovery.2fa_desactivacion_rechazada');
    Mail::assertNothingSent();
})->with(['reset_2fa', 'full_recovery']);

it('ni siquiera el CEO puede desactivar el 2FA a pedido', function () {
    [$cliente] = cuentaConDosPasos();
    [, $h] = staff('ceo');

    $this->postJson("/api/admin/clients/{$cliente->id}/recovery", ['mode' => 'reset_2fa'], $h)->assertForbidden();

    expect($cliente->fresh()->google2fa_secret)->not->toBeNull();
});

it('el operador manda el enlace al correo registrado y nunca lo ve', function () {
    [$cliente] = cuentaConDosPasos();
    [, $h] = staff();

    $res = $this->postJson("/api/admin/clients/{$cliente->id}/recovery", ['mode' => 'enviar_enlace_2fa'], $h)
        ->assertOk()->assertJson(['correo_enviado' => true, 'minutos' => 30]);

    Mail::assertSent(Recuperacion2faMail::class, fn ($m) => $m->hasTo($cliente->email) && $m->pidioSoporte && $m->minutos === 30);
    $token = tokenDelCorreo();
    expect($res->getContent())->not->toContain($token)->and($res->json())->not->toHaveKey('enlace');
    // En la base solo está el hash.
    expect(Recuperacion2fa::where('cliente_id', $cliente->id)->value('token_hash'))->not->toBe($token);
    expect(collect($this->eventos)->pluck(0))->toContain('admin.recovery.enviar_enlace_2fa');
    expect(json_encode($this->eventos))->not->toContain($token);
    expect($cliente->fresh()->google2fa_secret)->not->toBeNull(); // mandar el enlace no desactiva nada
});

it('no se manda enlace a una cuenta sin 2FA', function () {
    $sin = Cliente::create(['firebase_uid' => 'u-sin', 'email' => 'sin@test.com', 'username' => 'sin', 'nombre' => 'Sin', 'password' => 'x', 'role' => 'usuario', 'plan_activo' => 'ninguno']);
    [, $h] = staff();

    $this->postJson("/api/admin/clients/{$sin->id}/recovery", ['mode' => 'enviar_enlace_2fa'], $h)->assertStatus(422);
    Mail::assertNothingSent();
});

it('reenviar el enlace invalida el anterior', function () {
    [$cliente] = cuentaConDosPasos();
    $primero = enviarEnlaceComoSoporte($cliente);
    $segundo = (function () use ($cliente) {
        Mail::fake(); // limpia lo enviado para leer solo el reenvío
        return enviarEnlaceComoSoporte($cliente);
    })();

    expect($segundo)->not->toBe($primero);
    $h = tokenFirebase($cliente->firebase_uid, $cliente->email, true, time());
    $this->postJson('/api/2fa/recuperacion/canjear', ['token' => $primero], $h)->assertStatus(422);
    expect($cliente->fresh()->google2fa_secret)->not->toBeNull();
    $this->postJson('/api/2fa/recuperacion/canjear', ['token' => $segundo], $h)->assertOk();
});

it('canjear el enlace desactiva el 2FA, borra los códigos, cierra las sesiones verificadas y avisa por correo', function () {
    [$cliente] = cuentaConDosPasos();
    $token = enviarEnlaceComoSoporte($cliente);
    $h = tokenFirebase($cliente->firebase_uid, $cliente->email, true, time()); // login nuevo: 2FA pendiente

    $this->getJson('/api/2fa/status', $h)->assertStatus(403)->assertJsonPath('error', '2fa_required');
    $this->postJson('/api/2fa/recuperacion/canjear', ['token' => $token], $h)->assertOk()->assertJson(['success' => true]);

    expect($cliente->fresh()->google2fa_secret)->toBeNull()
        ->and(CodigoRespaldo2fa::where('cliente_id', $cliente->id)->count())->toBe(0);
    $this->getJson('/api/2fa/status', $h)->assertOk()->assertJsonPath('enabled', false);
    Mail::assertSent(SecurityAlertMail::class, fn ($m) => $m->hasTo($cliente->email) && $m->evento === '2fa_desactivado');
    expect(collect($this->eventos)->pluck(0))->toContain('2fa.recuperacion.canjeada');
});

it('el enlace se usa una sola vez', function () {
    [$cliente] = cuentaConDosPasos();
    $token = enviarEnlaceComoSoporte($cliente);
    $h = tokenFirebase($cliente->firebase_uid, $cliente->email, true, time());

    $this->postJson('/api/2fa/recuperacion/canjear', ['token' => $token], $h)->assertOk();
    $mensaje = $this->postJson('/api/2fa/recuperacion/canjear', ['token' => $token], $h)->assertStatus(422)->json('error');

    expect($mensaje)->toContain('no es válido, venció o ya se usó')
        ->and(collect($this->eventos)->where(0, '2fa.recuperacion.rechazada')->last()[2]['motivo'])->toBe('usado');
});

it('el enlace vence a los 30 minutos', function () {
    [$cliente] = cuentaConDosPasos();
    $token = enviarEnlaceComoSoporte($cliente);

    $this->travel(31)->minutes();
    $h = tokenFirebase($cliente->firebase_uid, $cliente->email, true, now()->timestamp); // travel() mueve now(), no time()
    $this->postJson('/api/2fa/recuperacion/canjear', ['token' => $token], $h)->assertStatus(422);

    expect($cliente->fresh()->google2fa_secret)->not->toBeNull()
        ->and(collect($this->eventos)->where(0, '2fa.recuperacion.rechazada')->last()[2]['motivo'])->toBe('expirado');
});

it('a los 29 minutos todavía sirve', function () {
    [$cliente] = cuentaConDosPasos();
    $token = enviarEnlaceComoSoporte($cliente);

    $this->travel(29)->minutes();
    $h = tokenFirebase($cliente->firebase_uid, $cliente->email, true, now()->timestamp);
    $this->postJson('/api/2fa/recuperacion/canjear', ['token' => $token], $h)->assertOk();
});

it('exige volver a verificar la identidad: sin un inicio de sesión reciente no se canjea y el enlace no se gasta', function () {
    [$cliente] = cuentaConDosPasos();
    $token = enviarEnlaceComoSoporte($cliente);

    $viejo = tokenFirebase($cliente->firebase_uid, $cliente->email, true, time() - 600);
    $this->postJson('/api/2fa/recuperacion/canjear', ['token' => $token], $viejo)
        ->assertStatus(403)->assertJsonPath('error', 'login_reciente_requerido');
    expect($cliente->fresh()->google2fa_secret)->not->toBeNull();

    $nuevo = tokenFirebase($cliente->firebase_uid, $cliente->email, true, time());
    $this->postJson('/api/2fa/recuperacion/canjear', ['token' => $token], $nuevo)->assertOk();
});

it('el enlace de otra cuenta no sirve ni se gasta; sin sesión de Firebase tampoco', function () {
    [$duena] = cuentaConDosPasos('uid-duena');
    [$otra] = cuentaConDosPasos('uid-otra');
    $token = enviarEnlaceComoSoporte($duena);

    $hOtra = tokenFirebase($otra->firebase_uid, $otra->email, true, time());
    $this->postJson('/api/2fa/recuperacion/canjear', ['token' => $token], $hOtra)->assertStatus(422);
    expect($otra->fresh()->google2fa_secret)->not->toBeNull()->and($duena->fresh()->google2fa_secret)->not->toBeNull();

    $this->postJson('/api/2fa/recuperacion/canjear', ['token' => $token])->assertStatus(401);

    $hDuena = tokenFirebase($duena->firebase_uid, $duena->email, true, time());
    $this->postJson('/api/2fa/recuperacion/canjear', ['token' => $token], $hDuena)->assertOk();
});

it('un token inventado se rechaza igual que uno vencido', function () {
    [$cliente] = cuentaConDosPasos();
    $h = tokenFirebase($cliente->firebase_uid, $cliente->email, true, time());

    $this->postJson('/api/2fa/recuperacion/canjear', ['token' => str_repeat('a', 48)], $h)
        ->assertStatus(422)->assertJsonPath('error', 'Este enlace no es válido, venció o ya se usó. Pedí uno nuevo.');
    expect(collect($this->eventos)->where(0, '2fa.recuperacion.rechazada')->last()[2]['motivo'])->toBe('invalido');
});

it('el usuario pide su propio enlace sin pasar por soporte, aunque tenga el 2FA bloqueado', function () {
    [$cliente] = cuentaConDosPasos();
    $h = tokenFirebase($cliente->firebase_uid, $cliente->email, true, time());

    foreach (range(1, 5) as $i) {
        $this->postJson('/api/2fa/verify', ['code' => '000000'], $h)->assertStatus(422);
    }
    $this->postJson('/api/2fa/verify', ['code' => '000000'], $h)->assertStatus(429)->assertJsonStructure(['retry_after']);

    $this->postJson('/api/2fa/recuperacion/solicitar', [], $h)->assertOk()->assertJson(['success' => true, 'minutos' => 30]);
    Mail::assertSent(Recuperacion2faMail::class, fn ($m) => $m->hasTo($cliente->email) && ! $m->pidioSoporte);
    expect(collect($this->eventos)->pluck(0))->toContain('2fa.recuperacion.solicitada');

    $this->postJson('/api/2fa/recuperacion/canjear', ['token' => tokenDelCorreo()], $h)->assertOk();
});

it('una cuenta sin 2FA no tiene nada que recuperar', function () {
    $h = tokenFirebase('uid-sin2fa', 'sin2fa@gmail.com', true, time());
    $this->postJson('/api/login', [], $h)->assertOk();

    $this->postJson('/api/2fa/recuperacion/solicitar', [], $h)->assertStatus(422);
    Mail::assertNothingSent();
});

it('si falla el envío del correo no se promete nada y el 2FA sigue activo', function () {
    [$cliente] = cuentaConDosPasos();
    Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp caído'));
    $h = tokenFirebase($cliente->firebase_uid, $cliente->email, true, time());

    $this->postJson('/api/2fa/recuperacion/solicitar', [], $h)->assertStatus(502)->assertJsonPath('success', false);
    expect($cliente->fresh()->google2fa_secret)->not->toBeNull();
});
