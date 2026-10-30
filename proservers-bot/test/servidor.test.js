'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { crearConfirmaciones, mensajeError, llamarDaemon } = require('../lib/servidor');

test('confirma con el botón: solo una vez', () => {
    const c = crearConfirmaciones();
    const t = c.crear('u1', { accion: 'detener', serverId: 'srv-1' });
    assert.deepEqual(c.consumir(t, 'u1'), { ok: true, datos: { accion: 'detener', serverId: 'srv-1' } });
    assert.deepEqual(c.consumir(t, 'u1'), { ok: false, motivo: 'inexistente' });
});

test('expira a los 60 segundos', () => {
    let ahora = 1000;
    const c = crearConfirmaciones({ ahora: () => ahora });
    const t = c.crear('u1', {});
    ahora += 59_999;
    assert.equal(c.consumir(crearToken(c, 'u1', () => ahora), 'u1').ok, true); // uno nuevo sigue vigente
    ahora += 60_001;
    assert.deepEqual(c.consumir(t, 'u1'), { ok: false, motivo: 'expirada' });
    assert.equal(c.tamano, 0);
});
function crearToken(c, uid) { return c.crear(uid, {}); }

test('solo quien lo pidió puede confirmar; otro no lo gasta ni lo cancela', () => {
    const c = crearConfirmaciones();
    const t = c.crear('u1', { accion: 'reiniciar' });
    assert.deepEqual(c.consumir(t, 'u2'), { ok: false, motivo: 'ajena' });
    c.cancelar(t, 'u2');
    assert.equal(c.consumir(t, 'u1').ok, true); // sigue vivo para el dueño
});

test('cancelar descarta la confirmación', () => {
    const c = crearConfirmaciones();
    const t = c.crear('u1', {});
    c.cancelar(t, 'u1');
    assert.equal(c.consumir(t, 'u1').ok, false);
});

test('los errores son claros y no filtran detalles internos', () => {
    assert.match(mensajeError(403), /vincul/);
    assert.match(mensajeError(423), /Hielo/);
    assert.match(mensajeError(400), /nick/);
    assert.match(mensajeError(500), /No pudimos/);
    assert.match(mensajeError(0), /No pudimos/);
});

test('llamarDaemon manda el secreto y devuelve estado + cuerpo; un corte de red da status 0', async () => {
    let visto;
    const ok = await llamarDaemon('http://x', 's3', '/api/bot/servidor', { a: 1 }, async (url, o) => { visto = { url, h: o.headers, b: o.body }; return { status: 200, json: async () => ({ success: true }) }; });
    assert.equal(ok.status, 200);
    assert.equal(visto.url, 'http://x/api/bot/servidor');
    assert.equal(visto.h['x-daemon-secret'], 's3');
    assert.equal((await llamarDaemon('http://x', 's', '/r', {}, async () => { throw new Error('red'); })).status, 0);
});
