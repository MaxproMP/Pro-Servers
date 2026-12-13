'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { secretoValido, ordenDelCerebro, puedeOperar, accesoArchivos, crearLimitador } = require('../lib/acceso');

test('el secret de Laravel se compara completo y falla cerrado', () => {
    assert.equal(secretoValido('abc123', 'abc123'), true);
    assert.equal(secretoValido('abc124', 'abc123'), false);
    assert.equal(secretoValido('abc', 'abc123'), false);
    assert.equal(secretoValido(undefined, 'abc123'), false);
    assert.equal(secretoValido('abc123', ''), false);       // sin secret configurado: nadie pasa
    assert.equal(secretoValido('', undefined), false);
});

test('solo el dueño o ceo/admin operan un servidor', () => {
    assert.equal(puedeOperar('u1', 'u1', 'usuario'), true);
    assert.equal(puedeOperar('u1', 'u2', 'usuario'), false);
    assert.equal(puedeOperar('u1', 'u2', 'soporte'), false);
    assert.equal(puedeOperar('u1', 'u2', 'admin'), true);
    assert.equal(puedeOperar('u1', 'u2', 'ceo'), true);
    assert.equal(puedeOperar(undefined, undefined, 'usuario'), false);
});

test('el gestor de archivos exige la función "archivos" del plan, salvo staff', () => {
    for (const f of ['', null, 'compartir', 'compartir,prueba', 'archivosx']) assert.equal(accesoArchivos(f, 'usuario'), false, String(f));
    for (const f of ['archivos', 'archivos,compartir', 'compartir, archivos']) assert.equal(accesoArchivos(f, 'usuario'), true, f);
    assert.equal(accesoArchivos(null, 'soporte'), true);
});

test('el limitador corta al superar el máximo y se reinicia con la ventana', () => {
    const permitir = crearLimitador(3, 1000);
    assert.deepEqual([1, 2, 3, 4].map(() => permitir('u', 0)), [true, true, true, false]);
    assert.equal(permitir('otro', 0), true);
    assert.equal(permitir('u', 1000), true);
});

test('servidoresPropios cuenta solo los servidores de los que la cuenta es dueña', () => {
    const { servidoresPropios } = require('../lib/acceso');
    const db = { dueno: { servers: [{ id: 'a' }, { id: 'b' }] }, vacio: { servers: [] }, raro: {} };
    assert.equal(servidoresPropios(db, 'dueno'), 2);
    assert.equal(servidoresPropios(db, 'vacio'), 0);
    assert.equal(servidoresPropios(db, 'raro'), 0);
    assert.equal(servidoresPropios(db, 'nadie'), 0);
    assert.equal(servidoresPropios(db, ''), 0);
    assert.equal(servidoresPropios(db, '__proto__'), 0); // un uid raro no lee propiedades heredadas
    assert.equal(servidoresPropios(null, 'dueno'), 0);
});

test('rutas de administración: secret válido y sin token de usuario', () => {
    const ok = { 'x-daemon-secret': 'abc123' };
    assert.equal(ordenDelCerebro(ok, 'abc123'), true);                                           // Laravel (NodeClient)
    assert.equal(ordenDelCerebro({ ...ok, authorization: 'Bearer tok-usuario' }, 'abc123'), false); // proxy de usuarios
    assert.equal(ordenDelCerebro({ ...ok, authorization: 'bearer x' }, 'abc123'), false);
    assert.equal(ordenDelCerebro({ ...ok, authorization: '  BEARER x' }, 'abc123'), false);
    assert.equal(ordenDelCerebro({ 'x-daemon-secret': 'otro' }, 'abc123'), false);
    assert.equal(ordenDelCerebro({}, 'abc123'), false);
    assert.equal(ordenDelCerebro(ok, ''), false);                                                 // sin secret configurado
    assert.equal(ordenDelCerebro(undefined, 'abc123'), false);
});
