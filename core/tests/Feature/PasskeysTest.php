<?php

use App\Models\AuditEvent;
use App\Models\Cliente;
use App\Models\LlaveAcceso;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Kreait\Laravel\Firebase\Facades\Firebase;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

const PK_ORIGEN = 'https://www.professional-servers.com.ar';
const PK_RP = 'professional-servers.com.ar';

beforeEach(function () {
    // MongoDB no existe en la suite: la auditoría se simula y se anota cada evento.
    $this->eventos = [];
    $eventos = &$this->eventos;
    $this->mock(AuditLogService::class)->shouldReceive('record')->andReturnUsing(function ($evento, $tipo, $actor, $server, $payload) use (&$eventos) {
        $eventos[] = [$evento, $tipo, $actor, $payload];

        return new AuditEvent();
    });
});

/* ---------- Autenticador de software: firma de verdad (ES256), sin navegador ---------- */

function b64u(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }
function b64ud(string $s): string { return base64_decode(strtr($s, '-_', '+/')); }
function cborBytes(string $b): string { $l = strlen($b); return $l < 24 ? chr(0x40 | $l).$b : ($l < 256 ? "\x58".chr($l).$b : "\x59".pack('n', $l).$b); }
function cborTexto(string $t): string { return chr(0x60 | strlen($t)).$t; }

/** Un autenticador nuevo: par de claves P-256, ID de credencial y contador en 0. */
function autenticador(): array
{
    $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $d = openssl_pkey_get_details($k)['ec'];

    return ['key' => $k, 'x' => str_pad($d['x'], 32, "\0", STR_PAD_LEFT), 'y' => str_pad($d['y'], 32, "\0", STR_PAD_LEFT), 'id' => random_bytes(32), 'contador' => 0, 'handle' => null];
}

/** Respuesta de navigator.credentials.create(). $m permite falsear origen, rpId, flags o desafío. */
function respuestaRegistro(array &$a, array $opciones, array $m = []): array
{
    $a['handle'] = b64ud($opciones['user']['id']);
    $flags = $m['flags'] ?? 0x45; // UP + UV + datos de credencial
    $cose = "\xA5\x01\x02\x03\x26\x20\x01\x21".cborBytes($a['x'])."\x22".cborBytes($a['y']);
    $authData = hash('sha256', $m['rp'] ?? PK_RP, true).chr($flags).pack('N', $a['contador']).str_repeat("\0", 16).pack('n', strlen($a['id'])).$a['id'].$cose;
    $att = "\xA3".cborTexto('fmt').cborTexto('none').cborTexto('attStmt')."\xA0".cborTexto('authData').cborBytes($authData);
    $cliente = json_encode(['type' => 'webauthn.create', 'challenge' => $m['desafio'] ?? $opciones['challenge'], 'origin' => $m['origen'] ?? PK_ORIGEN, 'crossOrigin' => false]);

    return ['id' => b64u($a['id']), 'rawId' => b64u($a['id']), 'type' => 'public-key', 'authenticatorAttachment' => 'platform',
        'response' => ['clientDataJSON' => b64u($cliente), 'attestationObject' => b64u($att), 'transports' => ['internal']], 'clientExtensionResults' => []];
}

/** Respuesta de navigator.credentials.get(): firma authData || SHA-256(clientDataJSON). */
function respuestaLogin(array &$a, array $opciones, array $m = []): array
{
    $a['contador'] = $m['contador'] ?? $a['contador'] + 1;
    $authData = hash('sha256', $m['rp'] ?? PK_RP, true).chr($m['flags'] ?? 0x05).pack('N', $a['contador']);
    $cliente = json_encode(['type' => 'webauthn.get', 'challenge' => $m['desafio'] ?? $opciones['challenge'], 'origin' => $m['origen'] ?? PK_ORIGEN, 'crossOrigin' => false]);
    openssl_sign($authData.hash('sha256', $cliente, true), $firma, $m['clave'] ?? $a['key'], OPENSSL_ALGO_SHA256);

    return ['id' => b64u($a['id']), 'rawId' => b64u($a['id']), 'type' => 'public-key', 'authenticatorAttachment' => 'platform',
        'response' => ['clientDataJSON' => b64u($cliente), 'authenticatorData' => b64u($authData), 'signature' => b64u($firma), 'userHandle' => b64u($a['handle'])], 'clientExtensionResults' => []];
}

/** tokenFirebase() cambia la identidad de TODAS las peticiones siguientes: para actuar como otra cuenta hay que volver a llamarlo. */
function como(string $uid, int $authTime = 100): array
{
    return tokenFirebase($uid, "$uid@gmail.com", true, $authTime);
}

/** Cuenta con sesión de Firebase simulada. Devuelve [cliente, cabeceras]. */
function cuentaPk(string $uid = 'uid-pk', int $authTime = 100): array
{
    $h = tokenFirebase($uid, "$uid@gmail.com", true, $authTime);
    test()->postJson('/api/login', [], $h)->assertOk();

    return [Cliente::where('firebase_uid', $uid)->firstOrFail(), $h];
}

/** Registra una llave de punta a punta y devuelve [autenticador, opciones de registro, respuesta del servidor]. */
function registrarLlave(array $h, ?string $nombre = 'Mi celular'): array
{
    $a = autenticador();
    $op = test()->postJson('/api/passkeys/opciones', [], $h)->assertOk()->json('opciones');
    $res = test()->postJson('/api/passkeys', ['credencial' => respuestaRegistro($a, $op), 'nombre' => $nombre], $h);

    return [$a, $op, $res];
}

/** Firebase simulado solo para emitir el token personalizado del ingreso con llave. */
function firebaseCustomToken(): object
{
    $reg = new class { public array $llamadas = []; };
    $auth = new class($reg) {
        public function __construct(private object $reg) {}
        public function createCustomToken(string $uid, array $claims = []): object
        {
            $this->reg->llamadas[] = [$uid, $claims];

            return new class { public function toString(): string { return 'token-personalizado-de-prueba'; } };
        }
    };
    Firebase::swap(new class($auth) { public function __construct(private object $a) {} public function auth(): object { return $this->a; } });

    return $reg;
}

function ingresoConLlave(array &$a, array $m = [], ?string $sesion = null, ?array $respuesta = null)
{
    $o = test()->postJson('/api/passkeys/login/opciones')->assertOk()->json();

    return test()->postJson('/api/passkeys/login', ['sesion' => $sesion ?? $o['sesion'], 'credencial' => $respuesta ?? respuestaLogin($a, $o['opciones'], $m)]);
}

/* ---------- Registro ---------- */

it('las opciones de registro exigen verificación de usuario, llave descubrible, sin atestación y con el RP ID del sitio', function () {
    [$c, $h] = cuentaPk();

    $op = $this->postJson('/api/passkeys/opciones', [], $h)->assertOk()->json('opciones');

    expect($op['rp']['id'])->toBe('professional-servers.com.ar')
        ->and($op['authenticatorSelection']['userVerification'])->toBe('required')
        ->and($op['authenticatorSelection']['residentKey'])->toBe('required')
        ->and($op['attestation'])->toBe('none')
        ->and(strlen(b64ud($op['challenge'])))->toBe(32)
        ->and(array_column($op['pubKeyCredParams'], 'alg'))->toBe([-7, -257]);
    // El ID de usuario es opaco: ni el correo ni el UID.
    expect(strlen(b64ud($op['user']['id'])))->toBe(32)->and($op['user']['id'])->not->toContain('uid-pk')->and(b64ud($op['user']['id']))->not->toContain($c->email);
});

it('registra una llave de punta a punta con un autenticador real y la lista sin exponer la clave', function () {
    [$c, $h] = cuentaPk();

    [, , $res] = registrarLlave($h, 'Mi celular');
    $res->assertCreated()->assertJsonPath('llave.nombre', 'Mi celular');

    $lista = $this->getJson('/api/passkeys', $h)->assertOk();
    expect($lista->json('llaves'))->toHaveCount(1)
        ->and($lista->json('llaves.0'))->toHaveKeys(['id', 'nombre', 'creada', 'ultimo_uso'])
        ->and($lista->json('llaves.0.ultimo_uso'))->toBeNull();
    expect($lista->getContent())->not->toContain('registro')->not->toContain('credential_id')->not->toContain('publicKey');
    expect(LlaveAcceso::where('cliente_id', $c->id)->count())->toBe(1)
        ->and(collect($this->eventos)->pluck(0))->toContain('passkey.registrada');
});

it('sin nombre la llave se llama "Llave de acceso"', function () {
    [, $h] = cuentaPk();

    [, , $res] = registrarLlave($h, null);

    $res->assertCreated()->assertJsonPath('llave.nombre', 'Llave de acceso');
});

it('rechaza un registro falsificado y no guarda nada', function (array $mod) {
    [$c, $h] = cuentaPk();
    $a = autenticador();
    $op = $this->postJson('/api/passkeys/opciones', [], $h)->assertOk()->json('opciones');

    $this->postJson('/api/passkeys', ['credencial' => respuestaRegistro($a, $op, $mod), 'nombre' => 'x'], $h)
        ->assertStatus(422)->assertJsonPath('error', 'No se pudo verificar la llave de acceso.');

    expect(LlaveAcceso::count())->toBe(0)->and(collect($this->eventos)->pluck(0))->toContain('passkey.registro_fallido');
})->with([
    'origen de otro sitio' => [['origen' => 'https://professional-servers.evil.com']],
    'RP ID distinto' => [['rp' => 'evil.com']],
    'desafío distinto' => [['desafio' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA']],
    'sin verificación de usuario' => [['flags' => 0x41]],
    'sin presencia de usuario' => [['flags' => 0x44]],
]);

it('un desafío de registro sirve una sola vez', function () {
    [, $h] = cuentaPk();
    $a = autenticador();
    $op = $this->postJson('/api/passkeys/opciones', [], $h)->json('opciones');
    $cred = respuestaRegistro($a, $op);

    $this->postJson('/api/passkeys', ['credencial' => $cred], $h)->assertCreated();
    $this->postJson('/api/passkeys', ['credencial' => $cred], $h)->assertStatus(422)->assertJsonPath('error', 'La operación venció. Volvé a intentarlo.');
    expect(LlaveAcceso::count())->toBe(1);
});

it('registrar sin pedir antes las opciones, o con el desafío vencido, falla', function () {
    [, $h] = cuentaPk();
    $a = autenticador();
    $op = $this->postJson('/api/passkeys/opciones', [], $h)->json('opciones');
    $cred = respuestaRegistro($a, $op);

    $this->travel(6)->minutes();
    $this->postJson('/api/passkeys', ['credencial' => $cred], $h)->assertStatus(422);
    expect(LlaveAcceso::count())->toBe(0);
});

it('no permite registrar dos veces la misma llave', function () {
    [, $h] = cuentaPk();
    [$a] = registrarLlave($h);

    $op = $this->postJson('/api/passkeys/opciones', [], $h)->json('opciones');
    expect($op['excludeCredentials'])->toHaveCount(1); // el navegador ni la ofrece
    $this->postJson('/api/passkeys', ['credencial' => respuestaRegistro($a, $op)], $h)->assertStatus(422)->assertJsonPath('error', 'Esa llave de acceso ya está registrada.');
});

it('limita las llaves por cuenta a 10', function () {
    [, $h] = cuentaPk();
    foreach (range(1, 10) as $i) {
        registrarLlave($h, "Llave $i")[2]->assertCreated();
        Cache::flush(); // limpia el contador de velocidad del test; no es parte de lo que se prueba
    }

    $this->postJson('/api/passkeys/opciones', [], $h)->assertStatus(422)->assertJsonPath('error', fn ($e) => str_contains($e, 'máximo'));
});

it('si la cuenta tiene 2FA, registrar, listar y borrar exigen haberlo verificado', function () {
    [$c] = cuentaPk('uid-2fa', time());
    $h = tokenFirebase('uid-2fa', 'uid-2fa@gmail.com', true, time());
    $secret = $this->postJson('/api/2fa/setup', [], $h)->assertOk()->json('secret');
    $this->postJson('/api/2fa/enable', ['code' => (new Google2FA())->getCurrentOtp($secret)], $h)->assertOk();

    $nuevo = tokenFirebase('uid-2fa', 'uid-2fa@gmail.com', true, time() + 5); // otro inicio de sesión: segundo paso pendiente
    $this->postJson('/api/passkeys/opciones', [], $nuevo)->assertStatus(403)->assertJsonPath('error', '2fa_required');
    $this->getJson('/api/passkeys', $nuevo)->assertStatus(403);

    $this->postJson('/api/2fa/verify', ['code' => (new Google2FA())->oathTotp($secret, (new Google2FA())->getTimestamp() + 1)], $nuevo)->assertOk();
    $this->postJson('/api/passkeys/opciones', [], $nuevo)->assertOk();
});

it('las rutas de gestión exigen sesión', function () {
    $this->getJson('/api/passkeys')->assertStatus(401);
    $this->postJson('/api/passkeys/opciones')->assertStatus(401);
    $this->postJson('/api/passkeys', ['credencial' => []])->assertStatus(401);
    $this->patchJson('/api/passkeys/1', ['nombre' => 'x'])->assertStatus(401);
    $this->deleteJson('/api/passkeys/1')->assertStatus(401);
});

/* ---------- Renombrar y eliminar ---------- */

it('renombra y elimina solo las llaves propias, y lo audita', function () {
    cuentaPk('uid-b');
    [, $h] = cuentaPk('uid-a');
    $id = registrarLlave($h)[2]->json('llave.id');

    $hOtra = como('uid-b');
    $this->patchJson("/api/passkeys/$id", ['nombre' => 'Notebook'], $hOtra)->assertNotFound();
    $this->deleteJson("/api/passkeys/$id", [], $hOtra)->assertNotFound();
    expect(LlaveAcceso::find($id)->nombre)->toBe('Mi celular');

    $h = como('uid-a');
    $this->patchJson("/api/passkeys/$id", ['nombre' => '  Notebook de casa '], $h)->assertOk()->assertJsonPath('llave.nombre', 'Notebook de casa');
    $this->deleteJson("/api/passkeys/$id", [], $h)->assertOk();

    expect(LlaveAcceso::count())->toBe(0)
        ->and(collect($this->eventos)->pluck(0)->all())->toContain('passkey.renombrada', 'passkey.eliminada');
});

it('valida el nombre de la llave', function (string $nombre) {
    [, $h] = cuentaPk();
    $id = registrarLlave($h)[2]->json('llave.id');

    $this->patchJson("/api/passkeys/$id", ['nombre' => $nombre], $h)->assertStatus(422);
    expect(LlaveAcceso::find($id)->nombre)->toBe('Mi celular');
})->with(['vacío' => [''], 'solo espacios' => ['   '], 'con etiquetas' => ['<script>x</script>'], 'muy largo' => [str_repeat('a', 61)]]);

/* ---------- Ingreso con llave ---------- */

it('las opciones de ingreso son públicas, exigen verificación de usuario y no revelan qué cuentas existen', function () {
    $r = $this->postJson('/api/passkeys/login/opciones')->assertOk()->json();

    expect($r['sesion'])->toHaveLength(40)
        ->and($r['opciones']['rpId'])->toBe('professional-servers.com.ar')
        ->and($r['opciones']['userVerification'])->toBe('required')
        ->and($r['opciones']['allowCredentials'] ?? [])->toBe([]) // vacío: cualquier llave del sitio sirve
        ->and(strlen(b64ud($r['opciones']['challenge'])))->toBe(32);
});

it('ingresa con una llave: entrega un token de Firebase con el claim de llave y actualiza contador y último uso', function () {
    [$c, $h] = cuentaPk();
    [$a] = registrarLlave($h);
    $firebase = firebaseCustomToken();

    ingresoConLlave($a)->assertOk()->assertJson(['success' => true, 'token' => 'token-personalizado-de-prueba']);

    expect($firebase->llamadas)->toBe([[$c->firebase_uid, ['ps_passkey' => true]]]);
    $llave = LlaveAcceso::where('cliente_id', $c->id)->first();
    expect($llave->ultimo_uso_at)->not->toBeNull()
        ->and(json_decode($llave->registro, true)['counter'])->toBe(1)
        ->and(collect($this->eventos)->firstWhere(0, 'passkey.login')[2])->toBe((string) $c->id);

    // Un segundo ingreso, con el contador siguiente, también funciona.
    ingresoConLlave($a)->assertOk();
    expect(json_decode($llave->fresh()->registro, true)['counter'])->toBe(2);
});

it('rechaza un ingreso falsificado con una respuesta genérica y lo audita sin exponer el motivo', function (array $mod) {
    [, $h] = cuentaPk();
    [$a] = registrarLlave($h);
    firebaseCustomToken();
    $mod = array_map(fn ($v) => $v === '__otra_clave__' ? openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]) : $v, $mod);

    $res = ingresoConLlave($a, $mod)->assertStatus(401);

    expect($res->json('error'))->toBe('No se pudo iniciar sesión con esa llave.')->and($res->json())->not->toHaveKey('token')
        ->and(collect($this->eventos)->pluck(0))->toContain('passkey.login_fallido')->not->toContain('passkey.login');
})->with([
    'firma de otra clave' => [['clave' => '__otra_clave__']],
    'origen de otro sitio' => [['origen' => 'https://professional-servers.evil.com']],
    'RP ID distinto' => [['rp' => 'evil.com']],
    'desafío distinto' => [['desafio' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA']],
    'sin verificación de usuario' => [['flags' => 0x01]],
]);

it('un desafío de ingreso sirve una sola vez: repetir la misma respuesta (replay) falla', function () {
    [, $h] = cuentaPk();
    [$a] = registrarLlave($h);
    firebaseCustomToken();
    $o = $this->postJson('/api/passkeys/login/opciones')->json();
    $resp = respuestaLogin($a, $o['opciones']);

    $this->postJson('/api/passkeys/login', ['sesion' => $o['sesion'], 'credencial' => $resp])->assertOk();
    $this->postJson('/api/passkeys/login', ['sesion' => $o['sesion'], 'credencial' => $resp])->assertStatus(401);
});

it('un contador que no avanza (llave clonada) se rechaza', function () {
    [, $h] = cuentaPk();
    [$a] = registrarLlave($h);
    firebaseCustomToken();

    ingresoConLlave($a, ['contador' => 5])->assertOk();
    ingresoConLlave($a, ['contador' => 3])->assertStatus(401);
    ingresoConLlave($a, ['contador' => 5])->assertStatus(401);
    ingresoConLlave($a, ['contador' => 6])->assertOk();
});

it('el desafío de ingreso vence a los 5 minutos', function () {
    [, $h] = cuentaPk();
    [$a] = registrarLlave($h);
    firebaseCustomToken();
    $o = $this->postJson('/api/passkeys/login/opciones')->json();
    $resp = respuestaLogin($a, $o['opciones']);

    $this->travel(6)->minutes();
    $this->postJson('/api/passkeys/login', ['sesion' => $o['sesion'], 'credencial' => $resp])->assertStatus(401);
});

it('rechaza una sesión inexistente, una llave desconocida y un cuerpo inválido', function () {
    [, $h] = cuentaPk();
    [$a] = registrarLlave($h);
    firebaseCustomToken();
    $o = $this->postJson('/api/passkeys/login/opciones')->json();

    $this->postJson('/api/passkeys/login', ['sesion' => str_repeat('x', 40), 'credencial' => respuestaLogin($a, $o['opciones'])])->assertStatus(401);

    $otra = autenticador();
    $otra['handle'] = $a['handle'];
    $o2 = $this->postJson('/api/passkeys/login/opciones')->json();
    $this->postJson('/api/passkeys/login', ['sesion' => $o2['sesion'], 'credencial' => respuestaLogin($otra, $o2['opciones'])])->assertStatus(401);

    $o3 = $this->postJson('/api/passkeys/login/opciones')->json();
    $this->postJson('/api/passkeys/login', ['sesion' => $o3['sesion'], 'credencial' => ['id' => 'x', 'type' => 'public-key']])->assertStatus(401);
    $this->postJson('/api/passkeys/login', ['sesion' => 'corta', 'credencial' => []])->assertStatus(422);
    $this->postJson('/api/passkeys/login', [])->assertStatus(422);
});

it('una cuenta dada de baja no puede entrar con su llave', function () {
    [$c, $h] = cuentaPk();
    [$a] = registrarLlave($h);
    firebaseCustomToken();
    $c->delete(); // baja lógica

    ingresoConLlave($a)->assertStatus(401);
});

it('la llave de una cuenta no sirve con el ID de usuario de otra', function () {
    [, $h1] = cuentaPk('uid-1');
    [$a1] = registrarLlave($h1);
    [, $h2] = cuentaPk('uid-2');
    [$a2] = registrarLlave($h2);
    firebaseCustomToken();

    $a1['handle'] = $a2['handle']; // el autenticador de la cuenta 1 dice ser la cuenta 2
    ingresoConLlave($a1)->assertStatus(401);
});

/* ---------- La sesión por llave frente al 2FA ---------- */

it('una sesión iniciada con llave (token personalizado con el claim) no vuelve a pedir el segundo paso', function () {
    [$c] = cuentaPk('uid-sf', time());
    $h = tokenFirebase('uid-sf', 'uid-sf@gmail.com', true, time());
    $secret = $this->postJson('/api/2fa/setup', [], $h)->json('secret');
    $this->postJson('/api/2fa/enable', ['code' => (new Google2FA())->getCurrentOtp($secret)], $h)->assertOk();

    $porGoogle = tokenFirebase('uid-sf', 'uid-sf@gmail.com', true, time() + 10);
    $this->getJson('/api/2fa/status', $porGoogle)->assertStatus(403);

    $porLlave = tokenFirebase('uid-sf', 'uid-sf@gmail.com', true, time() + 20, ['ps_passkey' => true, 'firebase' => ['sign_in_provider' => 'custom']]);
    $this->postJson('/api/login', [], $porLlave)->assertOk()->assertJsonPath('requires_2fa', false);
    $this->getJson('/api/2fa/status', $porLlave)->assertOk()->assertJsonPath('enabled', true);
});

it('el claim de llave solo cuenta en un token personalizado: no se puede aprovechar desde otro proveedor', function () {
    [$c] = cuentaPk('uid-fk', time());
    $h = tokenFirebase('uid-fk', 'uid-fk@gmail.com', true, time());
    $secret = $this->postJson('/api/2fa/setup', [], $h)->json('secret');
    $this->postJson('/api/2fa/enable', ['code' => (new Google2FA())->getCurrentOtp($secret)], $h)->assertOk();

    $falso = tokenFirebase('uid-fk', 'uid-fk@gmail.com', true, time() + 10, ['ps_passkey' => true, 'firebase' => ['sign_in_provider' => 'google.com']]);
    $this->getJson('/api/2fa/status', $falso)->assertStatus(403)->assertJsonPath('error', '2fa_required');
    $sinProveedor = tokenFirebase('uid-fk', 'uid-fk@gmail.com', true, time() + 11, ['ps_passkey' => true]);
    $this->getJson('/api/2fa/status', $sinProveedor)->assertStatus(403);
    $pkFalso = tokenFirebase('uid-fk', 'uid-fk@gmail.com', true, time() + 12, ['ps_passkey' => 'true', 'firebase' => ['sign_in_provider' => 'custom']]);
    $this->getJson('/api/2fa/status', $pkFalso)->assertStatus(403);
});

it('el panel de admin cuenta las llaves de acceso nuevas', function () {
    [$c, $h] = cuentaPk('uid-adm');
    registrarLlave($h);
    $staff = Cliente::create(['firebase_uid' => 'st-1', 'email' => 'st1@test.com', 'username' => 'st1', 'nombre' => 'S', 'password' => 'x', 'role' => 'admin', 'plan_activo' => 'ninguno']);
    $hs = tokenFirebase('st-1', 'st1@test.com', true, time());

    $cli = collect($this->getJson('/api/admin/clients', $hs)->assertOk()->json('clients'))->firstWhere('id', $c->id);

    expect($cli['has_webauthn'])->toBeTrue();
});
