<?php

use App\Models\AccesoCompartido;
use App\Models\AuditEvent;
use App\Models\Cliente;
use App\Models\PermisosServidor;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const AC_SRV = 'srv-1';

beforeEach(function () {
    config(['services.daemon.secret' => 'secreto-daemon']);
    // MongoDB no existe en la suite: la auditoría se simula y se anota cada evento.
    $this->eventos = [];
    $eventos = &$this->eventos;
    $this->mock(AuditLogService::class)->shouldReceive('record')->andReturnUsing(function ($evento, $tipo, $actor, $server, $payload) use (&$eventos) {
        $eventos[] = [$evento, $tipo, $actor, $server, $payload];

        return new AuditEvent();
    });
    // Demonio simulado: sabe quién es el dueño de cada servidor; todo lo demás responde que sí (para ver si Laravel lo deja pasar).
    $this->duenos = [AC_SRV => 'uid-dueno', 'srv-2' => 'uid-otro'];
    $duenos = &$this->duenos;
    $this->caido = false;      // true: el demonio no responde (502)
    $this->heredados = null;   // lista que devuelve /api/internal/miembros-heredados
    $caido = &$this->caido;
    $heredados = &$this->heredados;
    Http::fake(function (HttpRequest $r) use (&$duenos, &$caido, &$heredados) {
        if ($caido) {
            return Http::response([], 502);
        }
        if (parse_url($r->url(), PHP_URL_PATH) === '/api/internal/miembros-heredados') {
            return Http::response($heredados ?? ['servidores' => []]);
        }
        if (parse_url($r->url(), PHP_URL_PATH) === '/api/internal/dueno') {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return isset($duenos[$q['serverId'] ?? '']) ? Http::response(['uid' => $duenos[$q['serverId']]]) : Http::response(['error' => 'no existe'], 404);
        }

        return Http::response(['success' => true]);
    });
});

/** Crea la cuenta (si no existe) y devuelve las cabeceras de su sesión. tokenFirebase() cambia la identidad de TODAS las peticiones siguientes. */
function acComo(string $uid, string $rol = 'usuario'): array
{
    $c = Cliente::firstOrCreate(['firebase_uid' => $uid], ['email' => "$uid@test.com", 'username' => $uid, 'nombre' => $uid, 'password' => 'x', 'role' => $rol, 'plan_activo' => 'ninguno']);
    // Compartir el panel exige un plan con la función "compartir" (Hierro en adelante): el dueño de estos tests tiene Hierro.
    if ($uid === 'uid-dueno' && $c->wasRecentlyCreated) {
        conPlan($uid, 'hierro');
    }

    return tokenFirebase($uid, "$uid@test.com");
}

function acCuenta(string $uid): Cliente { return Cliente::where('firebase_uid', $uid)->firstOrFail(); }

/** Da al invitado una fila de permisos directamente (sin pasar por la API). */
function acDarAcceso(string $invitado, array $permisos, string $servidor = AC_SRV, string $dueno = 'uid-dueno'): AccesoCompartido
{
    acComo($invitado); acComo($dueno);

    return AccesoCompartido::create(['servidor_id' => $servidor, 'invitado_id' => acCuenta($invitado)->id, 'creado_por_id' => acCuenta($dueno)->id, 'permisos' => $permisos]);
}

/** Plan Oro activo: el gestor de archivos y Mine AI lo exigen a quien los usa, además del permiso. */
function acConOro(string $uid): void
{
    acComo($uid);
    conPlan($uid, 'oro');
}

function acLlamar(string $metodo, string $ruta, array $datos, array $h)
{
    return $metodo === 'GET'
        ? test()->getJson($ruta.'?'.http_build_query($datos), $h)
        : test()->postJson($ruta, $datos, $h);
}

/** Una acción representativa por permiso: [permiso, método, ruta, datos]. */
function acAcciones(): array
{
    $s = ['serverId' => AC_SRV];

    return [
        'iniciar' => ['iniciar', 'POST', '/api/server/start', $s],
        'detener' => ['detener', 'POST', '/api/server/stop', $s],
        'reiniciar (detener)' => ['detener', 'POST', '/api/server/restart', $s],
        'consola' => ['consola', 'POST', '/api/server/command', $s + ['command' => 'list']],
        // registro (Mine AI) ya no se reenvía al demonio: lo prueba MineAiCreditosTest.
        'jugadores' => ['jugadores', 'GET', '/api/server/players', $s],
        'opciones (ver)' => ['opciones', 'GET', '/api/server/settings', $s],
        'opciones (guardar)' => ['opciones', 'POST', '/api/server/settings', $s + ['maxPlayers' => 10]],
        'túnel (ver)' => ['tunel', 'GET', '/api/server/network', $s],
        'túnel (reiniciar)' => ['tunel', 'POST', '/api/server/network/reset', $s + ['modo' => 'reiniciar']],
        'túnel (registro)' => ['tunel', 'GET', '/api/server/playitlogs', $s],
        'túnel (IP)' => ['tunel', 'POST', '/api/project/ip', $s],
        'archivos (listar)' => ['archivos', 'GET', '/api/files/list', $s + ['path' => 'config']],
        'archivos (guardar)' => ['archivos', 'POST', '/api/files/save', $s + ['path' => 'server.properties', 'content' => 'x']],
        'archivos (renombrar)' => ['archivos', 'POST', '/api/files/rename', $s + ['from' => 'a.txt', 'to' => 'b.txt']],
        'mundos' => ['mundos', 'GET', '/api/files/list', $s + ['path' => 'world']],
        'mundos (Nether)' => ['mundos', 'POST', '/api/files/delete', $s + ['path' => 'world_nether/region/r.0.0.mca']],
        'plugins' => ['plugins', 'POST', '/api/files/upload?serverId='.AC_SRV.'&path=plugins&name=a.jar', []],
        'mods' => ['plugins', 'GET', '/api/files/list', $s + ['path' => 'mods']],
        'respaldos' => ['respaldos', 'GET', '/api/files/list', $s + ['path' => 'backups']],
        'software (jar)' => ['software', 'POST', '/api/files/save', $s + ['path' => 'server.jar', 'content' => 'x']],
        'software (libraries)' => ['software', 'GET', '/api/files/list', $s + ['path' => 'libraries']],
    ];
}

/* ---------- Quién puede administrar ---------- */

it('el dueño invita por usuario o correo y solo se ve el usuario del invitado', function () {
    acComo('uid-amigo');
    $h = acComo('uid-dueno');

    $a = $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => '@UID-AMIGO'], $h)->assertCreated();
    expect($a->json('member'))->toHaveKeys(['id', 'username', 'permisos', 'agregado', 'yo'])->and($a->json('member.username'))->toBe('uid-amigo')
        ->and($a->json('member.permisos'))->toBe([])->and($a->json('member.yo'))->toBeFalse();
    // Ni correo, ni UID de Firebase, ni nada más de la otra cuenta.
    expect($a->getContent())->not->toContain('uid-amigo@test.com')->not->toContain('firebase');

    $fila = AccesoCompartido::first();
    expect($fila->servidor_id)->toBe(AC_SRV)->and($fila->creado_por_id)->toBe(acCuenta('uid-dueno')->id)->and($fila->invitado_id)->toBe(acCuenta('uid-amigo')->id);

    acComo('uid-otro2');
    $h = acComo('uid-dueno'); // tokenFirebase() cambió la identidad: se vuelve a fijar
    $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => 'uid-otro2@test.com'], $h)->assertCreated();
    expect(AccesoCompartido::count())->toBe(2)->and(collect($this->eventos)->pluck(0)->all())->toBe(['server.acceso.invitado', 'server.acceso.invitado']);
});

it('al invitar se pueden conceder permisos y solo los delegables', function () {
    acComo('uid-amigo');
    $h = acComo('uid-dueno');

    $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => 'uid-amigo', 'permisos' => ['iniciar', 'consola']], $h)
        ->assertCreated()->assertJsonPath('member.permisos', ['iniciar', 'consola']);

    foreach ([1 => ['compartir'], 2 => ['duplicar'], 3 => ['reinstalar'], 4 => ['inventado'], 5 => ['iniciar', 'compartir']] as $n => $malos) {
        acComo("uid-b$n");
    }
    $h = acComo('uid-dueno');
    foreach ([1 => ['compartir'], 2 => ['duplicar'], 3 => ['reinstalar'], 4 => ['inventado'], 5 => ['iniciar', 'compartir']] as $n => $malos) {
        $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => "uid-b$n", 'permisos' => $malos], $h)->assertStatus(422);
    }
    expect(AccesoCompartido::count())->toBe(1);
});

it('un invitado no puede invitar, cambiar permisos ni quitar a otros, y el intento queda auditado', function () {
    $fila = acDarAcceso('uid-inv', ['iniciar', 'consola']);
    acDarAcceso('uid-inv2', ['iniciar']);
    acComo('uid-nuevo');
    $h = acComo('uid-inv');

    $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => 'uid-nuevo'], $h)->assertForbidden();
    $this->postJson('/api/server/members/permissions', ['serverId' => AC_SRV, 'memberId' => $fila->id, 'permisos' => ['iniciar', 'detener', 'consola', 'archivos']], $h)->assertForbidden();
    $otra = AccesoCompartido::where('invitado_id', acCuenta('uid-inv2')->id)->first();
    $this->postJson('/api/server/members/remove', ['serverId' => AC_SRV, 'memberId' => $otra->id], $h)->assertForbidden();

    expect(AccesoCompartido::count())->toBe(2)->and($fila->fresh()->permisos)->toBe(['iniciar', 'consola'])
        ->and(AccesoCompartido::find($otra->id))->not->toBeNull()
        ->and(collect($this->eventos)->pluck(0)->unique()->all())->toBe(['server.acceso.denegado'])
        ->and(collect($this->eventos)->pluck(4)->pluck('accion')->all())->toBe(['invitar', 'permisos', 'quitar']);
});

it('un usuario sin relación con el servidor no puede administrarlo, verlo ni actuar sobre él', function () {
    acDarAcceso('uid-inv', ['iniciar']);
    $fila = AccesoCompartido::first();
    acComo('uid-nuevo');
    $h = acComo('uid-extrano');

    $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => 'uid-nuevo'], $h)->assertForbidden();
    $this->postJson('/api/server/members/permissions', ['serverId' => AC_SRV, 'memberId' => $fila->id, 'permisos' => ['archivos']], $h)->assertForbidden();
    $this->postJson('/api/server/members/remove', ['serverId' => AC_SRV, 'memberId' => $fila->id], $h)->assertForbidden();
    $this->getJson('/api/server/members?serverId='.AC_SRV, $h)->assertForbidden();

    // Y no puede operarlo: ni una sola orden llega al demonio.
    foreach (acAcciones() as [, $m, $ruta, $datos]) {
        acLlamar($m, $ruta, $datos, $h)->assertForbidden();
    }
    $this->postJson('/api/project/clone', ['serverId' => AC_SRV], $h)->assertForbidden();
    $this->postJson('/api/project/delete', ['serverId' => AC_SRV], $h)->assertForbidden();
    expect(Http::recorded(fn (HttpRequest $r) => parse_url($r->url(), PHP_URL_PATH) !== '/api/internal/dueno')->count())->toBe(0)
        ->and(AccesoCompartido::count())->toBe(1);
});

it('el dueño de otro servidor tampoco puede administrar este', function () {
    acComo('uid-nuevo');
    $h = acComo('uid-otro'); // dueño de srv-2, no de srv-1

    $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => 'uid-nuevo'], $h)->assertForbidden();
    $this->postJson('/api/server/start', ['serverId' => AC_SRV], $h)->assertForbidden();
    $this->postJson('/api/server/start', ['serverId' => 'srv-2'], $h)->assertOk(); // el suyo sí
});

it('el dueño ve a todos los invitados; un invitado ve solo su propio acceso; sin correos', function () {
    acDarAcceso('uid-a', ['iniciar']);
    acDarAcceso('uid-b', ['consola', 'registro']);

    $dueno = $this->getJson('/api/server/members?serverId='.AC_SRV, acComo('uid-dueno'))->assertOk();
    expect($dueno->json('esDueno'))->toBeTrue()->and($dueno->json('permisosAplicados'))->toBeTrue()->and($dueno->json('maximo'))->toBe(10)
        ->and(collect($dueno->json('members'))->pluck('username')->all())->toBe(['uid-a', 'uid-b'])
        ->and($dueno->json('soloDueno'))->toBe(['compartir', 'duplicar', 'reinstalar']);
    expect($dueno->getContent())->not->toContain('@test.com');

    $inv = $this->getJson('/api/server/members?serverId='.AC_SRV, acComo('uid-b'))->assertOk();
    expect($inv->json('esDueno'))->toBeFalse()->and($inv->json('owner'))->toBe('uid-dueno')->and($inv->json('members'))->toHaveCount(1)
        ->and($inv->json('members.0.username'))->toBe('uid-b')->and($inv->json('members.0.yo'))->toBeTrue()->and($inv->json('members.0.permisos'))->toBe(['consola', 'registro']);
});

/* ---------- Cada permiso, concedido y no concedido ---------- */

it('cada permiso concedido deja pasar su acción al demonio', function (string $permiso, string $metodo, string $ruta, array $datos) {
    acConOro('uid-inv');
    acDarAcceso('uid-inv', [$permiso]); // solo ese permiso
    $h = acComo('uid-inv');

    acLlamar($metodo, $ruta, $datos, $h)->assertOk();

    expect(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), parse_url($ruta, PHP_URL_PATH)))->count())->toBe(1);
    // El demonio recibe además la cabecera firmada con los permisos de esa cuenta.
    Http::assertSent(function (HttpRequest $r) use ($permiso, $ruta) {
        if (! str_contains($r->url(), parse_url($ruta, PHP_URL_PATH))) {
            return false;
        }
        $mapa = json_decode(base64_decode($r->header('x-accesos')[0]), true);

        return $r->hasHeader('x-daemon-secret', 'secreto-daemon') && $mapa[AC_SRV]['p'] === [$permiso] && $mapa[AC_SRV]['o'] === 'uid-dueno';
    });
})->with(fn () => collect(acAcciones())->map(fn ($a) => $a)->all());

it('cada permiso NO concedido responde 403 y no llega nada al demonio', function (string $permiso, string $metodo, string $ruta, array $datos) {
    acConOro('uid-inv');
    acDarAcceso('uid-inv', array_values(array_diff(PermisosServidor::DELEGABLES, [$permiso]))); // todo MENOS ese
    $h = acComo('uid-inv');

    acLlamar($metodo, $ruta, $datos, $h)->assertForbidden()->assertJsonPath('success', false);

    expect(Http::recorded()->count())->toBe(0);
})->with(fn () => acAcciones());

it('sin ningún permiso solo puede ver el estado y las estadísticas', function () {
    acDarAcceso('uid-inv', []);
    $h = acComo('uid-inv');

    $this->getJson('/api/server/status?serverId='.AC_SRV, $h)->assertOk();
    $this->getJson('/api/server/stats?serverId='.AC_SRV, $h)->assertOk();
    $this->getJson('/api/project/deploy-status?serverId='.AC_SRV, $h)->assertOk();
    foreach (acAcciones() as [, $m, $ruta, $datos]) {
        acLlamar($m, $ruta, $datos, $h)->assertForbidden();
    }
});

it('acciones que son solo del dueño, o que no figuran en la matriz, se rechazan aunque tenga todos los permisos', function () {
    acDarAcceso('uid-inv', PermisosServidor::DELEGABLES);
    acConOro('uid-inv');
    $h = acComo('uid-inv');

    $this->postJson('/api/project/clone', ['serverId' => AC_SRV], $h)->assertForbidden();
    $this->postJson('/api/project/delete', ['serverId' => AC_SRV], $h)->assertForbidden();
    $this->postJson('/api/server/ruta-inventada', ['serverId' => AC_SRV], $h)->assertForbidden();
    $this->postJson('/api/files/delete', ['serverId' => AC_SRV, 'path' => '../otro/world'], $h)->assertForbidden(); // ".." nunca
    expect(Http::recorded()->count())->toBe(0);
});

it('la raíz de archivos pide cualquiera de los cinco permisos de archivos; con ninguno, 403', function () {
    acConOro('uid-inv');
    acDarAcceso('uid-inv', ['iniciar', 'consola', 'opciones']);
    $h = acComo('uid-inv');
    $this->getJson('/api/files/list?serverId='.AC_SRV, $h)->assertForbidden();

    AccesoCompartido::first()->update(['permisos' => ['respaldos']]);
    $this->getJson('/api/files/list?serverId='.AC_SRV, $h)->assertOk();
    $this->getJson('/api/files/list?serverId='.AC_SRV.'&path=world', $h)->assertForbidden(); // pero no entra a los mundos
});

it('mover entre categorías exige el permiso de origen y el de destino', function () {
    acConOro('uid-inv');
    acDarAcceso('uid-inv', ['archivos']);
    $h = acComo('uid-inv');

    $this->postJson('/api/files/rename', ['serverId' => AC_SRV, 'from' => 'notas.txt', 'to' => 'copia.txt'], $h)->assertOk();
    $this->postJson('/api/files/rename', ['serverId' => AC_SRV, 'from' => 'notas.txt', 'to' => 'world/notas.txt'], $h)->assertForbidden();
    $this->postJson('/api/files/rename', ['serverId' => AC_SRV, 'from' => 'world/level.dat', 'to' => 'level.dat'], $h)->assertForbidden();
    $this->postJson('/api/files/rename', ['serverId' => AC_SRV, 'from' => 'a.txt', 'to' => 'plugins/a.txt'], $h)->assertForbidden();
});

it('sin plan los archivos siguen cerrados aunque tenga el permiso; Mine AI usa el cupo del dueño', function () {
    acDarAcceso('uid-inv', ['archivos', 'registro']);
    $h = acComo('uid-inv');

    $this->getJson('/api/files/list?serverId='.AC_SRV.'&path=config', $h)->assertForbidden()->assertJsonPath('error', 'El gestor de archivos necesita un plan activo.');
    // El demonio simulado no devuelve log: el crédito del dueño se descuenta y se devuelve, y no se llama a la IA.
    $this->postJson('/api/server/mine-ai', ['serverId' => AC_SRV, 'vista' => '00000000-0000-4000-8000-000000000001'], $h)->assertOk()->assertJsonPath('saldo.cupo_mensual', 300);
});

it('con Redstone no se puede compartir el panel; desde Hierro sí', function () {
    acComo('uid-amigo');
    $h = acComo('uid-chico');
    $this->duenos['srv-chico'] = 'uid-chico';
    conPlan('uid-chico', 'redstone');

    $this->postJson('/api/server/members/add', ['serverId' => 'srv-chico', 'usuario' => 'uid-amigo'], $h)
        ->assertForbidden()->assertJsonPath('codigo', 'plan_sin_compartir');
    expect(AccesoCompartido::count())->toBe(0);

    $h = acComo('uid-dueno'); // Hierro
    $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => 'uid-amigo'], $h)->assertCreated();
});

it('ceo y admin siguen operando cualquier servidor sin ser invitados', function (string $rol) {
    $h = acComo('uid-staff', $rol);

    $this->postJson('/api/server/stop', ['serverId' => AC_SRV], $h)->assertOk();
})->with(['ceo', 'admin']);

it('soporte no opera servidores ajenos', function () {
    $h = acComo('uid-soporte', 'soporte');

    $this->postJson('/api/server/stop', ['serverId' => AC_SRV], $h)->assertForbidden();
});

it('un pedido con dos serverId distintos (cuerpo y query) se rechaza para que Laravel y el demonio lean el mismo', function () {
    acDarAcceso('uid-inv', ['iniciar']);
    $h = acComo('uid-inv');

    $this->postJson('/api/server/start?serverId=srv-2', ['serverId' => AC_SRV], $h)->assertStatus(422);
    expect(Http::recorded()->count())->toBe(0);
});

it('el navegador no puede falsificar la cabecera de accesos ni el invitado', function () {
    acDarAcceso('uid-inv', ['iniciar']);
    $falsa = base64_encode(json_encode([AC_SRV => ['p' => PermisosServidor::DELEGABLES, 'o' => 'x'], 'srv-2' => ['p' => PermisosServidor::DELEGABLES, 'o' => 'x']]));
    $h = acComo('uid-inv') + ['x-accesos' => $falsa];

    $this->postJson('/api/server/start', ['serverId' => AC_SRV, 'invitado' => ['uid' => 'atacante'], 'duenoUsername' => 'falso'], $h)->assertOk();

    Http::assertSent(function (HttpRequest $r) use ($falsa) {
        if (! str_ends_with($r->url(), '/api/server/start')) {
            return false;
        }
        $mapa = json_decode(base64_decode($r->header('x-accesos')[0]), true);

        return $r->header('x-accesos')[0] !== $falsa && array_keys($mapa) === [AC_SRV] && ! isset($r['invitado']) && ! isset($r['duenoUsername']);
    });
});

/* ---------- Límite, revocación y salida ---------- */

it('el límite de 10 invitados por servidor se respeta', function () {
    foreach (range(1, 9) as $i) {
        acDarAcceso("uid-i$i", ['iniciar']);
    }
    acComo('uid-i10'); acComo('uid-i11');
    $h = acComo('uid-dueno');

    $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => 'uid-i10'], $h)->assertCreated(); // el décimo entra
    $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => 'uid-i11'], $h)->assertStatus(422)->assertJsonPath('error', 'Máximo 10 invitados por servidor.');
    expect(AccesoCompartido::where('servidor_id', AC_SRV)->count())->toBe(10);

    // El tope es por servidor: otro servidor del mismo dueño arranca de cero.
    $this->duenos['srv-3'] = 'uid-dueno';
    $this->postJson('/api/server/members/add', ['serverId' => 'srv-3', 'usuario' => 'uid-i11'], $h)->assertCreated();
});

it('no se invita dos veces a la misma cuenta ni a uno mismo', function () {
    acComo('uid-amigo');
    $h = acComo('uid-dueno');

    $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => 'uid-amigo'], $h)->assertCreated();
    $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => 'uid-amigo'], $h)->assertStatus(409);
    $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => 'uid-dueno'], $h)->assertStatus(422);
    expect(AccesoCompartido::count())->toBe(1);
});

it('quitar el acceso corta el acceso de inmediato y avisa al demonio', function () {
    $fila = acDarAcceso('uid-inv', ['iniciar', 'consola']);
    $this->postJson('/api/server/start', ['serverId' => AC_SRV], acComo('uid-inv'))->assertOk();

    $this->postJson('/api/server/members/remove', ['serverId' => AC_SRV, 'memberId' => $fila->id], acComo('uid-dueno'))->assertOk();

    $h = acComo('uid-inv');
    $this->postJson('/api/server/start', ['serverId' => AC_SRV], $h)->assertForbidden();
    $this->postJson('/api/server/command', ['serverId' => AC_SRV, 'command' => 'list'], $h)->assertForbidden();
    $this->getJson('/api/server/status?serverId='.AC_SRV, $h)->assertForbidden(); // ni el estado
    $this->getJson('/api/server/members?serverId='.AC_SRV, $h)->assertForbidden();
    expect(AccesoCompartido::count())->toBe(0)->and(collect($this->eventos)->pluck(0)->all())->toContain('server.acceso.quitado');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/internal/acceso-cambiado') && $r['uid'] === 'uid-inv' && $r['serverId'] === AC_SRV && $r->hasHeader('x-daemon-secret', 'secreto-daemon'));
});

it('cambiar los permisos surte efecto de inmediato (quitar y dar)', function () {
    $fila = acDarAcceso('uid-inv', ['iniciar', 'consola']);
    $dueno = fn () => acComo('uid-dueno');

    $this->postJson('/api/server/command', ['serverId' => AC_SRV, 'command' => 'list'], acComo('uid-inv'))->assertOk();
    $this->postJson('/api/server/members/permissions', ['serverId' => AC_SRV, 'memberId' => $fila->id, 'permisos' => ['iniciar']], $dueno())->assertOk()->assertJsonPath('member.permisos', ['iniciar']);
    $this->postJson('/api/server/command', ['serverId' => AC_SRV, 'command' => 'list'], acComo('uid-inv'))->assertForbidden();
    $this->postJson('/api/server/stop', ['serverId' => AC_SRV], acComo('uid-inv'))->assertForbidden();

    $this->postJson('/api/server/members/permissions', ['serverId' => AC_SRV, 'memberId' => $fila->id, 'permisos' => ['iniciar', 'detener']], $dueno())->assertOk();
    $this->postJson('/api/server/stop', ['serverId' => AC_SRV], acComo('uid-inv'))->assertOk();

    expect(collect($this->eventos)->where(0, 'server.acceso.permisos_cambiados')->count())->toBe(2)
        ->and(collect($this->eventos)->where(0, 'server.acceso.permisos_cambiados')->first()[4])->toMatchArray(['invitado' => 'uid-inv', 'antes' => ['iniciar', 'consola'], 'despues' => ['iniciar']]);
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/internal/acceso-cambiado') && $r['uid'] === 'uid-inv');
});

it('no se pueden conceder permisos del dueño ni inexistentes al cambiarlos', function (array $permisos) {
    $fila = acDarAcceso('uid-inv', ['iniciar']);

    $this->postJson('/api/server/members/permissions', ['serverId' => AC_SRV, 'memberId' => $fila->id, 'permisos' => $permisos], acComo('uid-dueno'))->assertStatus(422);
    expect($fila->fresh()->permisos)->toBe(['iniciar']);
})->with([[['compartir']], [['duplicar']], [['reinstalar']], [['volar']], [['iniciar', 'compartir']]]);

it('un permiso repetido o fuera de orden se normaliza', function () {
    $fila = acDarAcceso('uid-inv', []);

    $this->postJson('/api/server/members/permissions', ['serverId' => AC_SRV, 'memberId' => $fila->id, 'permisos' => ['consola', 'iniciar', 'consola']], acComo('uid-dueno'))
        ->assertOk()->assertJsonPath('member.permisos', ['iniciar', 'consola']);
});

it('cambiar los permisos de una fila de otro servidor no se puede', function () {
    $fila = acDarAcceso('uid-inv', ['iniciar'], 'srv-2', 'uid-otro');

    // El dueño de srv-1 intenta tocar un acceso de srv-2 nombrándolo con su propio serverId.
    $this->postJson('/api/server/members/permissions', ['serverId' => AC_SRV, 'memberId' => $fila->id, 'permisos' => ['archivos']], acComo('uid-dueno'))->assertNotFound();
    $this->postJson('/api/server/members/remove', ['serverId' => AC_SRV, 'memberId' => $fila->id], acComo('uid-dueno'))->assertNotFound();
    expect($fila->fresh()->permisos)->toBe(['iniciar']);
});

it('un invitado puede salir por su cuenta del servidor, y solo de él', function () {
    $mia = acDarAcceso('uid-inv', ['iniciar']);
    $ajena = acDarAcceso('uid-inv2', ['iniciar']);
    $h = acComo('uid-inv');

    $this->postJson('/api/server/members/remove', ['serverId' => AC_SRV, 'memberId' => $ajena->id], $h)->assertForbidden();
    $this->postJson('/api/server/members/remove', ['serverId' => AC_SRV, 'memberId' => $mia->id], $h)->assertOk();

    expect(AccesoCompartido::pluck('id')->all())->toBe([$ajena->id])
        ->and(collect($this->eventos)->firstWhere(0, 'server.acceso.quitado')[4])->toMatchArray(['invitado' => 'uid-inv', 'salio_solo' => true]);
});

/* ---------- No se revela nada de otras cuentas ---------- */

it('invitar a una cuenta inexistente da la misma respuesta que a una congelada o sin acceso, sin revelar nada', function () {
    acComo('uid-congelada'); Cliente::where('firebase_uid', 'uid-congelada')->update(['estado' => 'congelado']);
    Cliente::create(['firebase_uid' => null, 'email' => 'sinfb@test.com', 'username' => 'sinfb', 'nombre' => 'x', 'password' => 'x', 'role' => 'usuario', 'plan_activo' => 'ninguno']);
    acComo('uid-real'); // existe una cuenta con username "uid-real" y correo "uid-real@test.com"
    $h = acComo('uid-dueno');

    $respuestas = collect(['nadie@test.com', 'nadie', '@nadie', 'uid-congelada', 'uid-congelada@test.com', 'sinfb', 'sinfb@test.com', 'uid-real@otrodominio.com', 'uid-rea', 'UID-REAL@TEST.COM.'])
        ->map(fn ($q) => $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => $q], $h));

    foreach ($respuestas as $r) {
        $r->assertNotFound();
        expect($r->json())->toBe(['success' => false, 'error' => 'No encontramos una cuenta activa con ese usuario o correo.']);
    }
    expect(AccesoCompartido::count())->toBe(0);
});

it('invitar no deja pasar un serverId inválido', function () {
    acComo('uid-amigo');
    $h = acComo('uid-dueno');

    foreach (['../x', 'AC_SRV 1', '', str_repeat('a', 65)] as $malo) {
        $this->postJson('/api/server/members/add', ['serverId' => $malo, 'usuario' => 'uid-amigo'], $h)->assertStatus(422);
    }
    $this->postJson('/api/server/members/add', ['serverId' => 'srv-desconocido', 'usuario' => 'uid-amigo'], $h)->assertForbidden(); // el demonio no lo conoce: nadie lo administra
});

it('si el demonio no responde, nadie administra un servidor (se niega, no se supone)', function () {
    acComo('uid-amigo');
    $this->caido = true;

    $this->postJson('/api/server/members/add', ['serverId' => AC_SRV, 'usuario' => 'uid-amigo'], acComo('uid-dueno'))->assertForbidden();
    expect(AccesoCompartido::count())->toBe(0);
});

/* ---------- Matriz y apoyo ---------- */

it('la matriz final: 15 permisos en 3 grupos, 12 delegables y 3 solo del dueño', function () {
    expect(PermisosServidor::GRUPOS)->toBe([
        'Control' => ['iniciar', 'detener', 'consola', 'registro', 'jugadores'],
        'Opciones' => ['opciones', 'tunel', 'reinstalar', 'duplicar', 'compartir'],
        'Archivos' => ['archivos', 'mundos', 'plugins', 'respaldos', 'software'],
    ]);
    expect(count(array_merge(...array_values(PermisosServidor::GRUPOS))))->toBe(15)->and(PermisosServidor::DELEGABLES)->toHaveCount(12)
        ->and(array_merge(PermisosServidor::DELEGABLES, PermisosServidor::SOLO_DUENO))->toHaveCount(15)
        ->and(array_diff(array_merge(...array_values(PermisosServidor::GRUPOS)), PermisosServidor::DELEGABLES, PermisosServidor::SOLO_DUENO))->toBe([]);
});

it('clasifica las rutas del gestor de archivos por categoría', function (string $ruta, array $esperado) {
    expect(PermisosServidor::permisosDeArchivo($ruta))->toBe($esperado);
})->with([
    'raíz' => ['', ['*archivos']], 'raíz con barra' => ['/', ['*archivos']], 'punto' => ['.', ['*archivos']],
    'world' => ['world', ['mundos']], 'world/region' => ['world/region/r.0.0.mca', ['mundos']], 'World mayúscula' => ['World/level.dat', ['mundos']],
    'nether' => ['world_nether', ['mundos']], 'end' => ['world_the_end/x', ['mundos']], 'bedrock worlds' => ['worlds/Mundo/db', ['mundos']],
    'world-1' => ['world-1', ['mundos']], 'worldbackup no es mundo' => ['worldbackup/x', ['archivos']], 'worldedit suelto' => ['worldedit.yml', ['archivos']],
    'plugins' => ['plugins', ['plugins']], 'plugin jar' => ['plugins/WorldEdit.jar', ['plugins']], 'mods' => ['mods/a.jar', ['plugins']], 'PLUGINS' => ['PLUGINS/x', ['plugins']],
    'backups' => ['backups/2026.zip', ['respaldos']], 'respaldos' => ['respaldos', ['respaldos']],
    'jar raíz' => ['server.jar', ['software']], 'paper jar' => ['paper-1.21.jar', ['software']], 'libraries' => ['libraries/x', ['software']], 'versions' => ['versions', ['software']],
    'cache' => ['cache/x', ['software']], 'script' => ['start.sh', ['software']], 'bat' => ['run.bat', ['software']], 'bedrock' => ['bedrock_server', ['software']],
    'jar en subcarpeta de config es archivo' => ['config/lib.jar', ['archivos']],
    'properties' => ['server.properties', ['archivos']], 'ops' => ['ops.json', ['archivos']], 'config' => ['config/x.yml', ['archivos']],
    'barras invertidas' => ['plugins\\x', ['plugins']], 'ruta con puntos' => ['./world/./x', ['mundos']],
]);

it('alcanza() exige todos los permisos pedidos y la raíz se cumple con cualquiera de los de archivos', function () {
    expect(PermisosServidor::alcanza([], []))->toBeTrue()
        ->and(PermisosServidor::alcanza(['iniciar'], ['iniciar', 'consola']))->toBeTrue()
        ->and(PermisosServidor::alcanza(['iniciar', 'consola'], ['iniciar']))->toBeFalse()
        ->and(PermisosServidor::alcanza(['*archivos'], ['software']))->toBeTrue()
        ->and(PermisosServidor::alcanza(['*archivos'], ['iniciar', 'consola', 'opciones']))->toBeFalse()
        ->and(PermisosServidor::alcanza(['archivos', 'plugins'], ['archivos']))->toBeFalse();
});

it('las rutas del demonio que no están en la matriz no se le permiten a un invitado', function () {
    expect(PermisosServidor::requeridos('POST', 'api/server/start'))->toBe(['iniciar'])
        ->and(PermisosServidor::requeridos('GET', 'api/server/start'))->toBeNull()
        ->and(PermisosServidor::requeridos('POST', 'api/project/delete'))->toBeNull()
        ->and(PermisosServidor::requeridos('POST', 'api/project/clone'))->toBeNull()
        ->and(PermisosServidor::requeridos('POST', 'api/server/loquesea'))->toBeNull()
        ->and(PermisosServidor::requeridos('POST', 'api/files/formatear'))->toBeNull()
        ->and(PermisosServidor::requeridos('POST', 'api/files/delete', ['path' => 'a/../world']))->toBeNull()
        ->and(PermisosServidor::requeridos('GET', 'api/server/status'))->toBe([]);
});

/* ---------- Internos del demonio ---------- */

it('el demonio consulta los permisos de una cuenta con el secreto compartido y nada más', function () {
    acDarAcceso('uid-inv', ['registro', 'consola']);

    $this->withHeaders(['x-daemon-secret' => 'secreto-daemon'])->postJson('/api/internal/acceso/consultar', ['serverId' => AC_SRV, 'uid' => 'uid-inv'])
        ->assertOk()->assertExactJson(['permisos' => ['consola', 'registro']]);
    $this->withHeaders(['x-daemon-secret' => 'secreto-daemon'])->postJson('/api/internal/acceso/consultar', ['serverId' => AC_SRV, 'uid' => 'uid-dueno'])
        ->assertOk()->assertExactJson(['permisos' => null]);
    $this->withHeaders(['x-daemon-secret' => 'secreto-daemon'])->postJson('/api/internal/acceso/consultar', ['serverId' => 'srv-2', 'uid' => 'uid-inv'])
        ->assertOk()->assertExactJson(['permisos' => null]);
    $this->withHeaders(['x-daemon-secret' => 'incorrecto'])->postJson('/api/internal/acceso/consultar', ['serverId' => AC_SRV, 'uid' => 'uid-inv'])->assertForbidden();
    $this->postJson('/api/internal/acceso/consultar', ['serverId' => AC_SRV, 'uid' => 'uid-inv'])->assertForbidden();
});

it('importa a los invitados del acceso anterior con todos los permisos delegables, sin duplicar y respetando el tope', function () {
    acComo('uid-dueno'); acComo('uid-a'); acComo('uid-b');
    $lista = ['servidores' => [['serverId' => AC_SRV, 'duenoUid' => 'uid-dueno', 'miembros' => [['uid' => 'uid-a'], ['uid' => 'uid-b'], ['uid' => 'uid-fantasma']]]]];
    $this->heredados = $lista;

    $this->artisan('accesos:importar-heredados --dry-run')->expectsOutputToContain('[simulación] importados: 2 · ya existían: 0 · sin cuenta: 1')->assertSuccessful();
    expect(AccesoCompartido::count())->toBe(0);

    $this->artisan('accesos:importar-heredados')->expectsOutputToContain('importados: 2 · ya existían: 0 · sin cuenta: 1')->assertSuccessful();
    expect(AccesoCompartido::count())->toBe(2)->and(AccesoCompartido::first()->permisos)->toBe(PermisosServidor::DELEGABLES);

    $this->artisan('accesos:importar-heredados')->expectsOutputToContain('importados: 0 · ya existían: 2')->assertSuccessful();
    expect(AccesoCompartido::count())->toBe(2);
});

it('si el demonio no responde, la importación no escribe nada', function () {
    $this->caido = true;

    $this->artisan('accesos:importar-heredados')->assertFailed();
    expect(AccesoCompartido::count())->toBe(0);
});
