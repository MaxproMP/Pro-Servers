'use strict';
// Auditoría de acciones sobre un servidor: encendido (server.power.*), consola (server.console.command) y clonado.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const { rolActor, primeraPalabra, datosEnergia, datosComando, datosClon } = require('../lib/auditoriaServidor');

const req = (uid, duenoUid, miembro = false) => ({ uid, servidor: { uid: duenoUid, miembro } });

test('rol del actor: dueño, invitado o staff', () => {
    assert.equal(rolActor({ actorUid: 'a', duenoUid: 'a', miembro: false }), 'dueno');
    assert.equal(rolActor({ actorUid: 'b', duenoUid: 'a', miembro: true }), 'invitado');
    assert.equal(rolActor({ actorUid: 'admin', duenoUid: 'a', miembro: false }), 'staff');
});

test('encendido: dueño, rol y ok; si falla, solo el código de error (nunca el mensaje)', () => {
    assert.deepEqual(datosEnergia(req('a', 'a'), true), { dueno_uid: 'a', rol: 'dueno', ok: true });
    const e = Object.assign(new Error('falló en /home/maximo/panel-node/servers/x'), { statusCode: 404 });
    assert.deepEqual(datosEnergia(req('b', 'a', true), false, e), { dueno_uid: 'a', rol: 'invitado', ok: false, error: '404' });
    assert.equal(datosEnergia(req('a', 'a'), false, new Error('x')).error, 'error');
    assert.ok(!JSON.stringify(datosEnergia(req('a', 'a'), false, e)).includes('/home'));
});

test('consola: solo la primera palabra, sin argumentos ni el texto completo', () => {
    assert.equal(primeraPalabra('op Jugador123'), 'op');
    assert.equal(primeraPalabra('/LOGIN clave-secreta'), 'login');
    assert.equal(primeraPalabra('   say   hola a todos'), 'say');
    assert.equal(primeraPalabra('minecraft:give @p diamond 64'), 'minecraft:give');
    assert.equal(primeraPalabra('@p'), '(otro)');
    assert.equal(primeraPalabra(''), '(otro)');
    assert.equal(primeraPalabra('x'.repeat(41)), '(otro)');
    const d = datosComando(req('admin', 'a'), 'authme register clave clave', true);
    assert.deepEqual(d, { dueno_uid: 'a', rol: 'staff', comando: 'authme', ok: true });
    assert.ok(!JSON.stringify(d).includes('clave'));
});

test('clonado: origen y servidor nuevo, con dueño y rol', () => {
    assert.deepEqual(datosClon(req('a', 'a'), 'srv-orig', 'srv-nuevo'), { dueno_uid: 'a', rol: 'dueno', origen: 'srv-orig', nuevo: 'srv-nuevo' });
});

// server.js no se puede levantar en los tests (Docker, Firebase): se verifica que cada ruta registre su evento.
const codigo = fs.readFileSync(path.join(__dirname, '..', 'server.js'), 'utf8');
const ruta = (desde, hasta) => {
    const i = codigo.indexOf(desde);
    assert.ok(i >= 0, desde);
    return codigo.slice(i, codigo.indexOf(hasta, i + desde.length));
};

test('server.js: start, stop y restart auditan éxito y error con req.uid como actor', () => {
    for (const accion of ['start', 'stop', 'restart']) {
        const r = ruta(`app.post('/api/server/${accion}'`, 'app.');
        assert.ok(r.includes(`registrarAuditoria('server.power.${accion}', req.uid, serverId, auditoriaServidor.datosEnergia(req, ok, e))`), accion);
        assert.ok(r.includes('auditar(true)') && r.includes('auditar(false, e)'), accion);
    }
});

test('server.js: la consola audita con datosComando (nunca el comando completo)', () => {
    const r = ruta("app.post('/api/server/command'", "app.get('/api/server/players'");
    assert.ok(r.includes("registrarAuditoria('server.console.command', req.uid, req.serverId, auditoriaServidor.datosComando(req, command, ok))"));
    assert.ok(r.includes('auditar(true)') && r.includes('auditar(false)'));
    assert.ok(!/registrarAuditoria\([^)]*\{[^}]*command[^}]*\}/.test(r), 'el comando no va en crudo al payload');
});

test('server.js: el clon marca el origen y crearServidor registra server.cloned con el id nuevo', () => {
    assert.ok(ruta("app.post('/api/project/clone'", 'return crearServidor').includes('req.clonDe = original.id'));
    const crear = ruta('async function crearServidor', 'const port = serverRecord.port;');
    assert.ok(crear.includes('const serverId = serverRecord.id;'));
    const despues = ruta('const port = serverRecord.port;', 'const host = reserva.host;');
    assert.ok(despues.includes("if (req.clonDe) void registrarAuditoria('server.cloned', uid, serverId, auditoriaServidor.datosClon(req, req.clonDe, serverId))"));
});
