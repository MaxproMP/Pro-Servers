'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { anonimizarLog } = require('../lib/anonimizarLog');
const { crearVistasPrevias } = require('../lib/vistaPreviaIa');

// Log de ejemplo con IP (v4 y v6), nombres de jugadores de Java y de Bedrock, UUID y XUID.
const LOG = [
    '[12:00:01] [Server thread/INFO]: Starting minecraft server version 1.21.4',
    '[12:00:02] [Server thread/INFO]: Starting Minecraft server on *:25565',
    '[12:01:10] [User Authenticator #1/INFO]: UUID of player Steve_Pro is 069a79f4-44e9-4726-a5be-fca90e38aaf5',
    '[12:01:10] [Server thread/INFO]: Steve_Pro[/181.45.23.199:54012] logged in with entity id 123 at (0.5, 64.0, 0.5)',
    '[12:01:10] [Server thread/INFO]: Steve_Pro joined the game',
    '[12:01:30] [Server thread/INFO]: Alex99[/2001:db8:85a3::8a2e:370:7334]:51000 logged in with entity id 124',
    '[12:01:30] [Server thread/INFO]: Alex99 joined the game',
    '[12:02:00] [Server thread/INFO]: <Alex99> hola Steve_Pro, mi ip es 10.0.0.25',
    '[12:02:05] [Server thread/INFO]: Steve_Pro issued server command: /tp Alex99',
    '[12:03:00] [Server thread/WARN]: Can\'t keep up! Is the server overloaded?',
    '[12:04:00] [Server thread/INFO]: Alex99 lost connection: Disconnected',
    '[12:04:00] [Server thread/INFO]: Alex99 left the game',
    '[2026-12-03 12:05:00:000 INFO] Player connected: Gamer Tag 7, xuid: 2535412345678901',
    '[2026-12-03 12:06:00:000 INFO] Player disconnected: Gamer Tag 7, xuid: 2535412345678901, pfid: abc',
    '[12:07:00] [Server thread/ERROR]: Encountered an unexpected exception java.lang.NullPointerException at mod.Roto.tick(Roto.java:42)',
].join('\n');

test('un log con IP y nombres no sale sin reemplazar', () => {
    const { texto, jugadores, ips } = anonimizarLog(LOG);
    for (const dato of ['Steve_Pro', 'Alex99', 'Gamer Tag 7', '181.45.23.199', '10.0.0.25', '2001:db8:85a3::8a2e:370:7334',
        '069a79f4-44e9-4726-a5be-fca90e38aaf5', '2535412345678901']) {
        assert.equal(texto.includes(dato), false, `quedó sin reemplazar: ${dato}`);
    }
    assert.equal(jugadores, 3);
    assert.equal(ips, 3);
    // Cada jugador conserva siempre el mismo marcador, numerado por orden de aparición.
    assert.match(texto, /UUID of player \[JUGADOR-1\] is \[UUID\]/);
    assert.match(texto, /\[JUGADOR-1\]\[\/\[IP\]:54012\] logged in/);
    assert.match(texto, /\[JUGADOR-2\]\[\/\[IP\]\]:51000 logged in/);
    assert.match(texto, /<\[JUGADOR-2\]> hola \[JUGADOR-1\], mi ip es \[IP\]/);
    assert.match(texto, /Player connected: \[JUGADOR-3\], xuid: \[XUID\]/);
    assert.match(texto, /Player disconnected: \[JUGADOR-3\], xuid: \[XUID\], pfid/);
});

test('lo que sirve para el diagnóstico queda igual: horas, versión, puerto, errores y clases', () => {
    const { texto } = anonimizarLog(LOG);
    for (const dato of ['[12:00:01]', 'version 1.21.4', '*:25565', '(0.5, 64.0, 0.5)', "Can't keep up!", 'java.lang.NullPointerException',
        'mod.Roto.tick(Roto.java:42)', '2026-12-03 12:05:00:000']) {
        assert.ok(texto.includes(dato), `se perdió: ${dato}`);
    }
});

test('un nombre que es prefijo de otro no deja restos ("Steve" y "Steve_2")', () => {
    const { texto } = anonimizarLog('Steve joined the game\nSteve_2 joined the game\n<Steve_2> hola Steve');
    assert.equal(texto, '[JUGADOR-1] joined the game\n[JUGADOR-2] joined the game\n<[JUGADOR-2]> hola [JUGADOR-1]');
});

test('las trazas de Java (<init>, <clinit>) no se confunden con el chat', () => {
    const traza = '[12:00:00] [Server thread/ERROR]: crash\n\tat net.minecraft.Foo.<init>(Foo.java:10)\n\tat a.B.<clinit>(B.java:3)\n[12:00:01] [Server thread/INFO]: <Steve> init listo';
    const { texto, jugadores } = anonimizarLog(traza);
    assert.equal(jugadores, 1);
    assert.ok(texto.includes('Foo.<init>(Foo.java:10)') && texto.includes('B.<clinit>(B.java:3)'));
    assert.ok(texto.endsWith('<[JUGADOR-1]> init listo'));
});

test('un log sin jugadores ni IP no cambia', () => {
    const limpio = '[12:00:00] [Server thread/INFO]: Done (3.1s)! For help, type "help"\n[12:00:01] [Server thread/INFO]: Preparing spawn area: 83%';
    assert.deepEqual(anonimizarLog(limpio), { texto: limpio, jugadores: 0, ips: 0 });
    assert.deepEqual(anonimizarLog(undefined), { texto: '', jugadores: 0, ips: 0 });
});

test('vista previa: se manda exactamente el texto confirmado, una sola vez, solo para ese servidor y antes de vencer', () => {
    let t = 1000;
    const v = crearVistasPrevias({ ttlMs: 500, ahora: () => t });
    const id = v.guardar('srv-1', 'texto anonimizado');
    assert.equal(v.tomar('srv-2', id), null); // otro servidor
    assert.equal(v.tomar('srv-1', id), 'texto anonimizado');
    assert.equal(v.tomar('srv-1', id), null); // ya se usó
    const otro = v.guardar('srv-1', 'x');
    t += 600;
    assert.equal(v.tomar('srv-1', otro), null); // venció
    const chico = crearVistasPrevias({ max: 2 });
    chico.guardar('a', '1'); chico.guardar('b', '2'); chico.guardar('c', '3');
    assert.equal(chico.cantidad(), 2);
});
