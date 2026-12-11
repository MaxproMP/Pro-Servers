'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { crearRegistro, SoloLectura } = require('../lib/registro');
const { reservarServidor } = require('../lib/reserva');
const { planMigracion } = require('../scripts/migrar-projects-a-mongo');
const { coleccionFalsa, logMudo } = require('./helpers/mongoFalso');

const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'ps-reg-'));
test.after(() => fs.rmSync(dir, { recursive: true, force: true }));
let n = 0;
const archivoNuevo = (contenido) => { const f = path.join(dir, `projects-${++n}.json`); if (contenido !== undefined) fs.writeFileSync(f, JSON.stringify(contenido)); return f; };
const srv = (id, extra = {}) => ({ id, name: id, edition: 'java', software: 'vanilla', version: 'LATEST', port: 25565, status: 'deploying', limits: { memoryMb: 2048, cpuCores: 1 }, ...extra });

async function registroConMongo(opciones = {}) {
    const col = coleccionFalsa(opciones);
    const archivo = archivoNuevo();
    const r = crearRegistro({ conectar: async () => col, archivo, log: logMudo, reintentoMs: 0 });
    assert.equal(await r.iniciar(), 'mongo');
    return { r, col, archivo };
}

test('al guardar, el registro nunca tiene el correo del cliente (ni en Mongo, ni en memoria, ni en la copia en disco)', async () => {
    const { r, col, archivo } = await registroConMongo();
    await r.insertar('uid-a', srv('srv-1', { email: 'cliente@ejemplo.com', correo: 'x@y.z' }), { cliente_id: 7, suscripcion_id: 9 });
    await r.actualizar('srv-1', { set: { email: 'otro@ejemplo.com', motd: 'hola' } });
    const enMongo = col.docs[0];
    assert.equal('email' in enMongo, false);
    assert.equal('correo' in enMongo, false);
    assert.equal(enMongo.dueno_uid, 'uid-a');
    assert.equal(enMongo.cliente_id, 7);
    assert.equal(enMongo.suscripcion_id, 9);
    assert.equal(enMongo.motd, 'hola');
    assert.equal(JSON.stringify(r.comoDB()).includes('@'), false);
    assert.equal(fs.readFileSync(archivo, 'utf8').includes('@'), false);
});

test('las lecturas devuelven el formato de siempre, sin campos internos, y son copias', async () => {
    const { r } = await registroConMongo();
    await r.insertar('uid-a', srv('srv-1'), { cliente_id: 7 });
    const hit = r.ubicar('srv-1');
    assert.equal(hit.uid, 'uid-a');
    assert.deepEqual(Object.keys(hit.srv).filter(k => ['dueno_uid', 'cliente_id', 'suscripcion_id', '_id'].includes(k)), []);
    hit.srv.name = 'cambiado a mano';
    assert.equal(r.ubicar('srv-1').srv.name, 'srv-1');
    assert.deepEqual(Object.keys(r.comoDB()), ['uid-a']);
    assert.equal(r.deUsuario('uid-a').length, 1);
    assert.equal(r.ubicar('no-existe'), null);
});

test('actualizar con set y unset; borrar uno y borrar todos los de una cuenta', async () => {
    const { r, col } = await registroConMongo();
    await r.insertar('uid-a', srv('srv-1', { port: 25565 }));
    await r.insertar('uid-a', srv('srv-2', { port: 25566 }));
    await r.insertar('uid-b', srv('srv-3', { port: 25567 }));
    await r.actualizar('srv-1', { set: { frozen: true, frozenMotivo: 'manual' } });
    assert.equal(r.ubicar('srv-1').srv.frozenMotivo, 'manual');
    await r.actualizar('srv-1', { set: { frozen: false }, unset: ['frozenMotivo'] });
    assert.equal('frozenMotivo' in r.ubicar('srv-1').srv, false);
    assert.equal('frozenMotivo' in col.docs.find(d => d.id === 'srv-1'), false);
    assert.equal(await r.actualizar('no-existe', { set: { x: 1 } }), false);
    await r.borrar('srv-2');
    assert.equal(r.ubicar('srv-2'), null);
    await r.borrarDeUsuario('uid-a');
    assert.deepEqual(col.docs.map(d => d.id), ['srv-3']);
    assert.equal(r.cantidad(), 1);
});

test('si Mongo falla al escribir, la operación da error y la memoria no cambia', async () => {
    const { r, col } = await registroConMongo();
    await r.insertar('uid-a', srv('srv-1'));
    col.estado.fallar = true;
    await assert.rejects(r.actualizar('srv-1', { set: { status: 'running' } }), /mongo caído/);
    await assert.rejects(r.insertar('uid-a', srv('srv-2', { port: 25566 })), /mongo caído/);
    await assert.rejects(r.borrar('srv-1'), /mongo caído/);
    assert.equal(r.ubicar('srv-1').srv.status, 'deploying');
    assert.equal(r.ubicar('srv-2'), null);
    assert.equal(r.cantidad(), 1);
});

test('crea los índices únicos de id y de puerto, y el de dueño', async () => {
    const { col } = await registroConMongo();
    const nombres = col.indices.map(i => i.opciones.name);
    assert.deepEqual(nombres, ['id_unico', 'host_puerto_unico', 'por_dueno']);
    assert.equal(col.indices[0].opciones.unique, true);
    assert.equal(col.indices[1].opciones.unique, true);
});

test('Mongo caído al arrancar: MODO LECTURA con la copia de projects.json; se puede leer pero no escribir ni crear', async () => {
    const archivo = archivoNuevo({ 'uid-a': { servers: [srv('srv-1', { email: 'viejo@ejemplo.com', status: 'running' })] } });
    const r = crearRegistro({ conectar: async () => { throw new Error('ECONNREFUSED'); }, archivo, log: logMudo, reintentoMs: 0 });
    assert.equal(await r.iniciar(), 'lectura');
    assert.equal(r.ubicar('srv-1').uid, 'uid-a');
    assert.equal(r.ubicar('srv-1').srv.email, undefined); // el correo viejo de la copia tampoco se expone
    await assert.rejects(r.insertar('uid-a', srv('srv-2')), SoloLectura);
    await assert.rejects(r.actualizar('srv-1', { set: { status: 'x' } }), SoloLectura);
    await assert.rejects(r.borrar('srv-1'), SoloLectura);
    const intento = reservarServidor({
        registro: r, uid: 'uid-a', cuenta: {}, plan: { memoria_mb: 2048, cpu_cores: 1, servidores_max: 5 }, limites: { memoryMb: 2048, cpuCores: 1 },
        nodo: { utilMb: 64000, cpu: 16 }, generarId: () => 'srv-x', armar: (id, port) => srv(id, { port }),
    });
    await assert.rejects(intento, (e) => e instanceof SoloLectura && e.status === 503);
});

test('cuando Mongo vuelve, el registro sale solo del modo lectura', async () => {
    const col = coleccionFalsa();
    let arriba = false;
    const r = crearRegistro({ conectar: async () => { if (!arriba) throw new Error('caído'); return col; }, archivo: archivoNuevo(), log: logMudo, reintentoMs: 20 });
    assert.equal(await r.iniciar(), 'lectura');
    arriba = true;
    await new Promise(res => setTimeout(res, 80));
    assert.equal(r.modo(), 'mongo');
    await r.insertar('uid-a', srv('srv-1'));
    assert.equal(col.docs.length, 1);
    r.detener();
});

test('seguro: si Mongo está vacío y projects.json tiene servidores, no se pisa nada (falta migrar) y queda en lectura', async () => {
    const col = coleccionFalsa();
    const archivo = archivoNuevo({ 'uid-a': { servers: [srv('srv-1')] } });
    const r = crearRegistro({ conectar: async () => col, archivo, log: logMudo, reintentoMs: 0 });
    assert.equal(await r.iniciar(), 'lectura');
    assert.equal(r.cantidad(), 1);
    assert.equal(JSON.parse(fs.readFileSync(archivo, 'utf8'))['uid-a'].servers[0].id, 'srv-1');
});

test('dos creaciones a la vez no se pisan: puertos distintos y la segunda ve la capacidad que tomó la primera', async () => {
    const { r, col } = await registroConMongo({ demoraMs: 30 }); // la escritura tarda: sin candado se intercalarían
    let k = 0;
    const pedir = (uid) => reservarServidor({
        registro: r, uid, cuenta: { cliente_id: 1 }, plan: { memoria_mb: 4096, cpu_cores: 2, servidores_max: 5 }, limites: { memoryMb: 4096, cpuCores: 2 },
        nodo: { utilMb: 12000, cpu: 6 }, ramPorDefectoMb: 2048, generarId: () => `srv-${++k}`, armar: (id, port) => srv(id, { port, limits: { memoryMb: 4096, cpuCores: 2 } }),
    });
    const resultados = await Promise.all([pedir('uid-a'), pedir('uid-b'), pedir('uid-c'), pedir('uid-d')]);
    const creados = resultados.filter(x => x.record).map(x => x.record);
    const rechazados = resultados.filter(x => x.rechazo).map(x => x.rechazo.codigo);
    assert.equal(creados.length, 2); // 12 GB útiles / 4 GB = 2 (el tercero ya no entra por CPU 6/2 = 3, pero sí por RAM: 2)
    assert.deepEqual(rechazados, ['sin_capacidad', 'sin_capacidad']);
    assert.deepEqual(creados.map(s => s.port).sort(), [25565, 25566]);
    assert.equal(new Set(col.docs.map(d => d.port)).size, col.docs.length);
});

test('el cupo de servidores por cuenta se respeta aunque los pedidos lleguen juntos', async () => {
    const { r } = await registroConMongo({ demoraMs: 20 });
    let k = 0;
    const pedir = () => reservarServidor({
        registro: r, uid: 'uid-a', cuenta: {}, plan: { memoria_mb: 1024, cpu_cores: 1, servidores_max: 1 }, limites: { memoryMb: 1024, cpuCores: 1 },
        nodo: { utilMb: 64000, cpu: 16 }, generarId: () => `srv-${++k}`, armar: (id, port) => srv(id, { port }),
    });
    const [a, b] = await Promise.all([pedir(), pedir()]);
    assert.ok(a.record);
    assert.equal(b.rechazo.codigo, 'cupo_agotado');
});

test('si una creación falla en Mongo, el candado se libera y la siguiente sigue', async () => {
    const { r, col } = await registroConMongo();
    let k = 0;
    const pedir = () => reservarServidor({
        registro: r, uid: `uid-${k}`, cuenta: {}, plan: { memoria_mb: 1024, cpu_cores: 1, servidores_max: 5 }, limites: { memoryMb: 1024, cpuCores: 1 },
        nodo: { utilMb: 64000, cpu: 16 }, generarId: () => `srv-${++k}`, armar: (id, port) => srv(id, { port }),
    });
    col.estado.fallar = true;
    await assert.rejects(pedir(), /mongo caído/);
    col.estado.fallar = false;
    assert.ok((await pedir()).record);
});

test('migración: quita el correo, completa el dueño y saltea ids o puertos que ya están en Mongo', () => {
    const json = {
        'uid-a': { servers: [srv('srv-1', { port: 25565, email: 'a@b.c' }), srv('srv-2', { port: 25566 })] },
        'uid-b': { servers: [srv('srv-3', { port: 25570 }), { sinId: true }] },
    };
    const { insertar, salteados } = planMigracion(json, [{ id: 'srv-2', port: 25599 }, { id: 'srv-9', port: 25570 }]);
    assert.deepEqual(insertar.map(d => d.id), ['srv-1']);
    assert.equal(insertar[0].dueno_uid, 'uid-a');
    assert.equal('email' in insertar[0], false);
    assert.equal(insertar[0].cliente_id, null);
    assert.deepEqual(salteados.map(s => s.id), ['srv-2', 'srv-3']);
});
