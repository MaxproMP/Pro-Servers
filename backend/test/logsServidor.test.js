'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { crearLogsServidor, esCaida, limpiar, MAX_BYTES } = require('../lib/logsServidor');
const { coleccionFalsa, logMudo } = require('./helpers/mongoFalso');

const ev = (Action, name, exitCode) => ({ Type: 'container', Action, Actor: { Attributes: { name, exitCode } } });

test('crea el índice TTL de 30 días sobre creado_at', async () => {
    const col = coleccionFalsa();
    const l = crearLogsServidor({ conectar: async () => col, leerLog: async () => '', log: logMudo });
    assert.equal(await l.iniciar(), true);
    const ttl = col.indices.find(i => i.opciones.name === 'ttl_30_dias');
    assert.deepEqual(ttl.campos, { creado_at: 1 });
    assert.equal(ttl.opciones.expireAfterSeconds, 30 * 24 * 60 * 60);
});

test('guarda una foto por cada uno de los 4 momentos, con dueño y fecha; rechaza otros motivos e ids inválidos', async () => {
    const col = coleccionFalsa();
    const leidas = [];
    const l = crearLogsServidor({ conectar: async () => col, leerLog: async (id, n) => { leidas.push([id, n]); return 'línea 1\nlínea 2'; }, duenoDe: () => 'uid-a', log: logMudo });
    for (const m of ['apagado', 'caida', 'reinicio']) assert.equal(await l.foto('srv-1', m), true);
    assert.equal(await l.foto('srv-1', 'mine_ai', { texto: 'lo que analizó Mine AI' }), true);
    assert.equal(await l.foto('srv-1', 'en_vivo'), false);
    assert.equal(await l.foto('../etc', 'apagado'), false);
    assert.deepEqual(col.docs.map(d => d.motivo), ['apagado', 'caida', 'reinicio', 'mine_ai']);
    assert.equal(col.docs[0].dueno_uid, 'uid-a');
    assert.equal(col.docs[0].lineas, 2);
    assert.ok(col.docs[0].creado_at instanceof Date);
    assert.equal(col.docs[3].texto, 'lo que analizó Mine AI');
    assert.deepEqual(leidas, [['srv-1', 300], ['srv-1', 300], ['srv-1', 300]]); // Mine AI no vuelve a leer: usa el mismo log
});

test('una foto nunca rompe la acción: Mongo caído o Docker sin el contenedor devuelven false sin lanzar', async () => {
    const caido = crearLogsServidor({ conectar: async () => { throw new Error('ECONNREFUSED'); }, leerLog: async () => 'x', log: logMudo });
    assert.equal(await caido.foto('srv-1', 'apagado'), false);
    const col = coleccionFalsa();
    const sinContenedor = crearLogsServidor({ conectar: async () => col, leerLog: async () => { const e = new Error('no such container'); e.statusCode = 404; throw e; }, log: logMudo });
    assert.equal(await sinContenedor.foto('srv-1', 'apagado'), false);
    col.estado.fallar = true;
    const conFalla = crearLogsServidor({ conectar: async () => col, leerLog: async () => 'x', log: logMudo });
    assert.equal(await conFalla.foto('srv-1', 'reinicio'), false);
});

test('el texto se limpia (colores y bytes de control) y se recorta conservando el final', () => {
    assert.equal(limpiar('\x1b[31mERROR\x1b[0m listo\x01\x02'), 'ERROR listo');
    const largo = 'a'.repeat(MAX_BYTES) + 'FINAL';
    const t = limpiar(largo);
    assert.ok(Buffer.byteLength(t) <= MAX_BYTES);
    assert.ok(t.endsWith('FINAL'));
});

test('caídas: solo mc-*, "die" con código anormal u "oom", y nunca cuando lo detuvo el propio demonio', () => {
    const propias = new Map([['srv-2', Date.now() + 60000], ['srv-3', Date.now() - 1]]);
    assert.deepEqual(esCaida(ev('die', 'mc-srv-1', '1'), propias), { serverId: 'srv-1', codigo: '1' });
    assert.deepEqual(esCaida(ev('oom', 'mc-srv-1'), propias), { serverId: 'srv-1', codigo: 'oom' });
    assert.equal(esCaida(ev('die', 'mc-srv-1', '0'), propias), null); // se cerró bien
    assert.equal(esCaida(ev('die', 'mc-srv-1', '143'), propias), null); // docker stop
    assert.equal(esCaida(ev('die', 'playit-srv-1', '1'), propias), null);
    assert.equal(esCaida(ev('die', 'mc-srv-2', '137'), propias), null); // lo detuvo el demonio hace instantes
    assert.deepEqual(esCaida(ev('die', 'mc-srv-3', '137'), propias), { serverId: 'srv-3', codigo: '137' }); // marca vencida
    assert.equal(esCaida({ Type: 'image', Action: 'die', Actor: { Attributes: { name: 'mc-x' } } }, propias), null);
});
