<?php

use App\Http\Middleware\FirebaseTokenMiddleware;
use App\Models\Cliente;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use PragmaRX\Google2FA\Google2FA;

function clienteCon2fa(string $secret): Cliente
{
    $c = new Cliente(['email' => 't@proservers.com', 'role' => 'usuario']);
    $c->id = 7;
    $c->google2fa_secret = Crypt::encryptString($secret);

    return $c;
}

it('rechaza un código TOTP incorrecto', function () {
    $secret = (new Google2FA())->generateSecretKey();

    $this->withoutMiddleware(FirebaseTokenMiddleware::class)
        ->actingAs(clienteCon2fa($secret))
        ->postJson('/api/2fa/verify', ['code' => '000000'])
        ->assertStatus(422);

    expect(Cache::has('2fa:7:0'))->toBeFalse();
});

it('acepta un código TOTP válido y marca la sesión como verificada', function () {
    $g = new Google2FA();
    $secret = $g->generateSecretKey();

    $this->withoutMiddleware(FirebaseTokenMiddleware::class)
        ->actingAs(clienteCon2fa($secret))
        ->postJson('/api/2fa/verify', ['code' => $g->getCurrentOtp($secret)])
        ->assertOk();

    expect(Cache::has('2fa:7:0'))->toBeTrue();
});

it('solo el CEO asigna roles de staff', function (string $rol) {
    $this->withoutMiddleware(FirebaseTokenMiddleware::class)
        ->actingAs(new Cliente(['role' => $rol]))
        ->postJson('/api/admin/staff/add', ['emailToStaff' => 'x@test.com'])
        ->assertForbidden();
})->with(['usuario', 'soporte', 'admin']);

it('un usuario común no puede ver el staff', function () {
    $this->withoutMiddleware(FirebaseTokenMiddleware::class)
        ->actingAs(new Cliente(['role' => 'usuario']))
        ->getJson('/api/admin/staff/list')
        ->assertForbidden();
});

it('el soporte no accede a los tickets si es un usuario común', function () {
    $this->withoutMiddleware(FirebaseTokenMiddleware::class)
        ->actingAs(new Cliente(['role' => 'usuario']))
        ->getJson('/api/admin/support-tickets')
        ->assertForbidden();
});

// --- Bloqueo por intentos fallidos y código de un solo uso ---

function verificar2fa($test, string $secret, string $code)
{
    return $test->withoutMiddleware(FirebaseTokenMiddleware::class)
        ->actingAs(clienteCon2fa($secret))
        ->postJson('/api/2fa/verify', ['code' => $code]);
}

it('bloquea la verificación tras 5 fallos seguidos, incluso con un código correcto', function () {
    $g = new Google2FA();
    $secret = $g->generateSecretKey();

    foreach (range(1, 5) as $i) {
        verificar2fa($this, $secret, '000000')->assertStatus(422);
    }

    verificar2fa($this, $secret, $g->getCurrentOtp($secret))
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonPath('retry_after', fn ($s) => $s > 0 && $s <= 900);

    expect(Cache::has('2fa:7:0'))->toBeFalse();
});

it('el bloqueo se levanta a los 15 minutos', function () {
    $g = new Google2FA();
    $secret = $g->generateSecretKey();

    foreach (range(1, 5) as $i) {
        verificar2fa($this, $secret, '000000');
    }
    verificar2fa($this, $secret, $g->getCurrentOtp($secret))->assertStatus(429);

    $this->travel(16)->minutes();

    verificar2fa($this, $secret, $g->getCurrentOtp($secret))->assertOk();
});

it('un acierto reinicia el contador de fallos', function () {
    $g = new Google2FA();
    $secret = $g->generateSecretKey();

    foreach (range(1, 4) as $i) {
        verificar2fa($this, $secret, '000000')->assertStatus(422);
    }
    verificar2fa($this, $secret, $g->getCurrentOtp($secret))->assertOk();
    foreach (range(1, 4) as $i) {
        verificar2fa($this, $secret, '000000')->assertStatus(422);
    }
});

it('un código válido sirve una sola vez', function () {
    $g = new Google2FA();
    $secret = $g->generateSecretKey();
    $codigo = $g->getCurrentOtp($secret);

    verificar2fa($this, $secret, $codigo)->assertOk();
    verificar2fa($this, $secret, $codigo)
        ->assertStatus(422)
        ->assertJsonPath('error', 'Ese código ya se usó. Esperá el siguiente.');
});

it('el bloqueo es por cuenta: otra cuenta sigue pudiendo verificar', function () {
    $g = new Google2FA();
    $secret = $g->generateSecretKey();

    foreach (range(1, 5) as $i) {
        verificar2fa($this, $secret, '000000');
    }

    $otra = clienteCon2fa($secret);
    $otra->id = 8;
    $this->withoutMiddleware(FirebaseTokenMiddleware::class)
        ->actingAs($otra)
        ->postJson('/api/2fa/verify', ['code' => $g->getCurrentOtp($secret)])
        ->assertOk();
});
