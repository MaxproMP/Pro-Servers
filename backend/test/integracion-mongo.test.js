'use strict';
/**
 * Integración contra un MongoDB REAL de prueba (nunca el de producción). Se saltea si no está MONGO_URI_PRUEBA.
 * La corre test/correr-integracion-mongo.sh: levanta un mongo:8.0 descartable en una red interna, corre la fase "arriba",
 * detiene Mongo y corre la fase "caido" (reinicio del demonio con Mongo caído → modo lectura).
 *   MONGO_URI_PRUEBA   mongodb://mongo-prueba:27017
 *   FASE               arriba | caido
 *   DIR_COMPARTIDO     carpeta que sobrevive entre fases (copia projects.json)
 *   ARRANCAR_SERVER=1  además arranca server.js de verdad y lo consulta por HTTP
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const { spawn } = require('child_process');

const URI = process.env.MONGO_URI_PRUEBA;
const FASE = process.env.FASE || 'arriba';
const DIR = process.env.DIR_COMPARTIDO || '/tmp';
const BASE = 'proservers_prueba_integracion';
const ARCHIVO = path.join(DIR, 'projects.json');
const omitir = !URI && 'sin MONGO_URI_PRUEBA: integración salteada';

const logMudo = { log() {}, warn() {}, error() {} };

function conectarCon(uri, coleccion) {
    const { MongoClient } = require('mongoose').mongo;
    const clientes = [];
    const conectar = async () => {
        const c = new MongoClient(uri, { serverSelectionTimeoutMS: 2500 });
        clientes.push(c);
        await c.connect();
        return c.db(BASE).collection(coleccion);
    };
    conectar.cerrar = () => Promise.all(clientes.map(c => c.close().catch(() => {})));
    return conectar;
}

const srv = (id, port, extra = {}) => ({ id, name: id, edition: 'java', software: 'vanilla', version: 'LATEST', port, status: 'running', limits: { memoryMb: 2048, cpuCores: 1 }, ...extra });

async function arrancarServer(env) {
    const hijo = spawn(process.execPath, ['server.js'], { cwd: path.join(__dirname, '..'), env: { ...process.env, ...env }, stdio: ['ignore', 'pipe', 'pipe'] });
    let salida = '';
    hijo.stdout.on('data', d => { salida += d; });
    hijo.stderr.on('data', d => { salida += d; });
    const base = `http://127.0.0.1:${env.PORT}`;
    for (let i = 0; i < 60; i++) {
        try { const r = await fetch(`${base}/ping`); if (r.ok) return { hijo, base, salida: () => salida }; } catch {}
        await new Promise(r => setTimeout(r, 250));
    }
    hijo.kill('SIGKILL');
    throw new Error('server.js no arrancó:\n' + salida.slice(-2000));
}

test('FASE arriba: registro, candado, índices reales, TTL de 30 días, sin correo y migración', { skip: omitir || FASE !== 'arriba' }, async () => {
    const { crearRegistro } = require('../lib/registro');
    const { reservarServidor } = require('../lib/reserva');
    const { crearLogsServidor } = require('../lib/logsServidor');
    const conectar = conectarCon(URI, 'servidores');
    const col = await conectar();
    await col.deleteMany({});
    const r = crearRegistro({ conectar, archivo: ARCHIVO, log: logMudo, reintentoMs: 0 });
    assert.equal(await r.iniciar(), 'mongo');

    // Tres creaciones a la vez contra Mongo real: puertos distintos, sin pasarse de la capacidad (alcanza para 2).
    let k = 0;
    const pedir = (uid) => reservarServidor({
        registro: r, uid, cuenta: { cliente_id: 41, suscripcion_id: 77 }, plan: { memoria_mb: 4096, cpu_cores: 2, servidores_max: 3 },
        limites: { memoryMb: 4096, cpuCores: 2 }, nodo: { utilMb: 8192, cpu: 8 }, generarId: () => `srv-int-${++k}`,
        armar: (id, port) => srv(id, port, { status: 'deploying', limits: { memoryMb: 4096, cpuCores: 2 }, email: 'no-debe-guardarse@ejemplo.com' }),
    });
    const res = await Promise.all([pedir('uid-uno'), pedir('uid-dos'), pedir('uid-tres')]);
    assert.equal(res.filter(x => x.record).length, 2);
    assert.equal(res.filter(x => x.rechazo?.codigo === 'sin_capacidad').length, 1);
    const docs = await col.find({}, { projection: { _id: 0 } }).toArray();
    assert.deepEqual(docs.map(d => d.port).sort(), [25565, 25566]);
    for (const d of docs) {
        assert.equal('email' in d, false, 'el registro no guarda el correo');
        assert.equal(d.cliente_id, 41);
        assert.equal(d.suscripcion_id, 77);
        assert.ok(d.dueno_uid.startsWith('uid-'));
    }

    // El índice único de "port" es la segunda barrera: Mongo rechaza un puerto repetido aunque se saltee el candado.
    await assert.rejects(col.insertOne(srv('srv-int-dup', 25565, { dueno_uid: 'uid-x' })), (e) => e.code === 11000);
    await assert.rejects(col.insertOne(srv('srv-int-1', 25999, { dueno_uid: 'uid-x' })), (e) => e.code === 11000);
    const indices = (await col.indexes()).map(i => i.name);
    for (const n of ['id_unico', 'host_puerto_unico', 'por_dueno']) assert.ok(indices.includes(n), n);

    // Fotos del log: índice TTL real de 30 días y un documento guardado.
    const conectarLogs = conectarCon(URI, 'logs_servidor');
    const logs = crearLogsServidor({ conectar: conectarLogs, leerLog: async () => 'Done (3.1s)! For help, type "help"', duenoDe: () => 'uid-uno', log: logMudo });
    assert.equal(await logs.foto('srv-int-1', 'apagado'), true);
    const cl = await conectarLogs();
    const ttl = (await cl.indexes()).find(i => i.name === 'ttl_30_dias');
    assert.equal(ttl.expireAfterSeconds, 2592000);
    assert.equal(await cl.countDocuments({ servidor_id: 'srv-int-1', motivo: 'apagado' }), 1);

    // La copia en disco (para el modo lectura) quedó escrita y sin correos.
    const copia = fs.readFileSync(ARCHIVO, 'utf8');
    assert.equal(copia.includes('@'), false);
    assert.equal(Object.values(JSON.parse(copia)).flatMap(d => d.servers).length, 2);

    // Migración: simula sin escribir, aplica, y una segunda vez no duplica.
    const { main } = require('../scripts/migrar-projects-a-mongo');
    const viejo = path.join(DIR, 'projects-viejo.json');
    fs.writeFileSync(viejo, JSON.stringify({ 'uid-viejo': { servers: [srv('srv-viejo-1', 25600, { email: 'viejo@ejemplo.com' }), srv('srv-viejo-2', 25565)] } }));
    const env = { MONGO_URI_SERVIDORES: URI, MONGO_DB_SERVIDORES: BASE };
    assert.equal(await main([`--archivo=${viejo}`], env, logMudo), 0);
    assert.equal(await col.countDocuments({ id: 'srv-viejo-1' }), 0, 'la simulación no escribe');
    assert.equal(await main([`--archivo=${viejo}`, '--aplicar'], env, logMudo), 0);
    const migrado = await col.findOne({ id: 'srv-viejo-1' });
    assert.equal(migrado.dueno_uid, 'uid-viejo');
    assert.equal('email' in migrado, false);
    assert.equal(await col.countDocuments({ id: 'srv-viejo-2' }), 0, 'puerto 25565 ya usado: se saltea');
    assert.equal(await main([`--archivo=${viejo}`, '--aplicar'], env, logMudo), 0);
    assert.equal(await col.countDocuments({ id: 'srv-viejo-1' }), 1, 'no duplica');
    await col.deleteOne({ id: 'srv-viejo-1' });
    fs.writeFileSync(ARCHIVO, JSON.stringify(r.comoDB())); // la fase siguiente parte de esta copia (2 servidores)

    if (process.env.ARRANCAR_SERVER === '1') {
        const s = await arrancarServer({ PORT: '3991', NODE_SECRET_KEY: 'secreto-prueba', MONGO_URI_SERVIDORES: URI, MONGO_DB_SERVIDORES: BASE });
        try {
            assert.equal((await (await fetch(`${s.base}/ping`)).json()).registro, 'mongo');
            const h = { 'x-daemon-secret': 'secreto-prueba', 'Content-Type': 'application/json' };
            assert.deepEqual(await (await fetch(`${s.base}/api/internal/servidores-propios?uid=uid-uno`, { headers: h })).json(), { cantidad: 1 });
            const f = await fetch(`${s.base}/api/admin/freeze`, { method: 'POST', headers: h, body: JSON.stringify({ uid: 'uid-uno', freeze: true }) });
            assert.equal(f.status, 200);
            assert.equal((await col.findOne({ dueno_uid: 'uid-uno' })).frozenMotivo, 'manual');
            await fetch(`${s.base}/api/admin/freeze`, { method: 'POST', headers: h, body: JSON.stringify({ uid: 'uid-uno', freeze: false }) });
            assert.equal('frozenMotivo' in (await col.findOne({ dueno_uid: 'uid-uno' })), false);
        } finally { s.hijo.kill('SIGTERM'); }
    }
    await conectar.cerrar();
    await conectarLogs.cerrar();
});

test('FASE caido: el demonio reinicia con Mongo caído → modo lectura con la copia; leer sí, escribir y crear no', { skip: omitir || FASE !== 'caido' }, async () => {
    const { crearRegistro, SoloLectura } = require('../lib/registro');
    const { reservarServidor } = require('../lib/reserva');
    const conectar = conectarCon(URI, 'servidores');
    const r = crearRegistro({ conectar, archivo: ARCHIVO, log: logMudo, reintentoMs: 0 });
    assert.equal(await r.iniciar(), 'lectura');
    assert.equal(r.cantidad(), 2);
    assert.equal(r.deUsuario('uid-uno').length, 1);
    const intento = reservarServidor({
        registro: r, uid: 'uid-cuatro', cuenta: {}, plan: { memoria_mb: 1024, cpu_cores: 1, servidores_max: 1 }, limites: { memoryMb: 1024, cpuCores: 1 },
        nodo: { utilMb: 64000, cpu: 16 }, generarId: () => 'srv-int-x', armar: (id, port) => srv(id, port),
    });
    await assert.rejects(intento, (e) => e instanceof SoloLectura);

    if (process.env.ARRANCAR_SERVER === '1') {
        const s = await arrancarServer({ PORT: '3992', NODE_SECRET_KEY: 'secreto-prueba', MONGO_URI_SERVIDORES: URI, MONGO_DB_SERVIDORES: BASE });
        try {
            assert.equal((await (await fetch(`${s.base}/ping`)).json()).registro, 'lectura');
            assert.match(s.salida(), /MODO LECTURA/);
            const h = { 'x-daemon-secret': 'secreto-prueba', 'Content-Type': 'application/json' };
            assert.deepEqual(await (await fetch(`${s.base}/api/internal/servidores-propios?uid=uid-uno`, { headers: h })).json(), { cantidad: 1 });
            assert.equal((await (await fetch(`${s.base}/api/internal/dueno?serverId=srv-int-1`, { headers: h })).json()).uid, 'uid-uno');
            const f = await fetch(`${s.base}/api/admin/freeze`, { method: 'POST', headers: h, body: JSON.stringify({ uid: 'uid-uno', freeze: true }) });
            assert.equal(f.status, 503);
            assert.equal((await f.json()).codigo, 'registro_solo_lectura');
        } finally { s.hijo.kill('SIGTERM'); }
    }
});
