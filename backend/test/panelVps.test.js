'use strict';
// Fase 1 de feature/panel-vps-node: copia atómica, borrado contra creación, puerto por (host, port), límites de Redstone,
// conexión directa y limpiador de servidores atascados.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { crearRegistro, SoloLectura } = require('../lib/registro');
const { reservarServidor } = require('../lib/reserva');
const { borrarServidor, datosAuditoriaBorrado } = require('../lib/borrado');
const { hostsDesdeEntorno, redDe, ordenarPorLibre } = require('../lib/hosts');
const { limitesDePlan } = require('../lib/limites');
const { getServerEnv } = require('../lib/despliegue');
const { capacidadDelNodo, asignado, evaluarDespliegue, puertoLibre } = require('../lib/capacidad');
const { crearLimpiador, motivoAtascado, opcionesDesdeEntorno } = require('../lib/limpiador');
const { coleccionFalsa, logMudo } = require('./helpers/mongoFalso');

const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'ps-vps-'));
test.after(() => fs.rmSync(dir, { recursive: true, force: true }));
let n = 0;
const MIN = 60000;
const srv = (id, extra = {}) => ({ id, name: id, edition: 'java', software: 'paper', version: 'LATEST', port: 25565, status: 'running', limits: { memoryMb: 2048, cpuCores: 1 }, createdAt: new Date().toISOString(), ...extra });

async function registroConMongo(opciones = {}) {
    const col = coleccionFalsa(opciones);
    const archivo = path.join(dir, `projects-${++n}.json`);
    const log = { ...logMudo, errores: [], error(m) { this.errores.push(m); } };
    const r = crearRegistro({ conectar: async () => col, archivo, log, reintentoMs: 0 });
    assert.equal(await r.iniciar(), 'mongo');
    return { r, col, archivo, log };
}

const HOST = (id, utilMb = 64000, cpu = 16, ipPublica = '203.0.113.10') => ({ id, ipPublica, ipBind: ipPublica, red: ipPublica ? 'directa' : 'playit', capacidad: { utilMb, cpu } });
const pedido = (r, { uid = 'uid-a', hosts = [HOST('vps-1')], k = { n: 0 }, mem = 1024, max = 9 } = {}) => reservarServidor({
    registro: r, uid, cuenta: {}, plan: { memoria_mb: mem, cpu_cores: 1, servidores_max: max }, limites: { memoryMb: mem, cpuCores: 1 }, hosts,
    generarId: () => `srv-${uid}-${++k.n}`, armar: (id, port, host) => srv(id, { port, status: 'deploying', red: host.red, limits: { memoryMb: mem, cpuCores: 1 } }),
});

// --- Copia atómica de projects.json ---

test('copia de respaldo atómica: se escribe por archivo temporal + rename y no deja temporales', async () => {
    const { r, archivo } = await registroConMongo();
    const renombres = [];
    const original = fs.renameSync;
    fs.renameSync = (a, b) => { renombres.push([path.basename(a), path.basename(b)]); return original(a, b); };
    try { await r.insertar('uid-a', srv('srv-1')); } finally { fs.renameSync = original; }
    assert.deepEqual(renombres, [[`${path.basename(archivo)}.tmp-${process.pid}`, path.basename(archivo)]]);
    assert.equal(JSON.parse(fs.readFileSync(archivo, 'utf8'))['uid-a'].servers[0].id, 'srv-1');
    assert.deepEqual(fs.readdirSync(path.dirname(archivo)).filter(f => f.includes('.tmp-')), []);
});

test('copia atómica: si la escritura falla a mitad, la copia anterior queda entera y no quedan temporales', async () => {
    const { r, archivo } = await registroConMongo();
    await r.insertar('uid-a', srv('srv-1'));
    const antes = fs.readFileSync(archivo, 'utf8');
    const original = fs.writeFileSync;
    fs.writeFileSync = (destino, datos, ...resto) => {
        if (typeof destino === 'number') { original(destino, String(datos).slice(0, 10), ...resto); throw new Error('disco lleno (simulado)'); }
        return original(destino, datos, ...resto);
    };
    try { await r.insertar('uid-a', srv('srv-2', { port: 25566 })); } finally { fs.writeFileSync = original; }
    assert.equal(fs.readFileSync(archivo, 'utf8'), antes); // la copia anterior, intacta
    assert.deepEqual(fs.readdirSync(path.dirname(archivo)).filter(f => f.includes('.tmp-')), []);
    assert.equal(r.cantidad(), 2); // Mongo y la memoria sí tienen el alta
});

test('copia corrupta: se registra el error y, sin Mongo, el registro queda en lectura sin servidores (no se crea nada)', async () => {
    const archivo = path.join(dir, `corrupto-${++n}.json`);
    fs.writeFileSync(archivo, '{"uid-a": {"servers": [');
    const errores = [];
    const r = crearRegistro({ conectar: async () => { throw new Error('caído'); }, archivo, log: { ...logMudo, error: (m) => errores.push(m) }, reintentoMs: 0 });
    assert.equal(await r.iniciar(), 'lectura');
    assert.equal(r.cantidad(), 0);
    assert.match(errores[0], /no es un JSON válido/);
    await assert.rejects(pedido(r), SoloLectura);
});

// --- Borrado contra creación concurrente ---

test('borrado contra creación concurrente: el borrado espera el candado y nunca deja el puerto tomado dos veces', async () => {
    const { r, col } = await registroConMongo({ demoraMs: 25 }); // Mongo lento: sin candado se intercalarían
    await r.insertar('uid-a', srv('srv-viejo', { port: 25565, host: 'vps-1', red: 'directa' }));
    const orden = [];
    const quitarRecursos = async (s) => { orden.push(`quitar ${s.id}`); await new Promise(res => setTimeout(res, 30)); };
    const [creado, borrado] = await Promise.all([
        pedido(r, { uid: 'uid-b' }).then(x => { orden.push('creado'); return x; }),
        borrarServidor({ registro: r, serverId: 'srv-viejo', enDeploy: () => false, quitarRecursos }),
    ]);
    assert.equal(borrado, null);
    assert.equal(creado.record.port, 25566); // la creación entró primero y vio el puerto del viejo ocupado
    assert.deepEqual(orden, ['creado', 'quitar srv-viejo']);
    assert.deepEqual(col.docs.map(d => [d.id, d.port]), [['srv-uid-b-1', 25566]]);
});

test('borrado mientras su deploy sigue en curso: 409 y no se toca nada', async () => {
    const { r, col } = await registroConMongo();
    const { record } = await pedido(r);
    let quitados = 0;
    const res = await borrarServidor({ registro: r, serverId: record.id, enDeploy: (id) => id === record.id, quitarRecursos: async () => { quitados++; } });
    assert.equal(res.status, 409);
    assert.equal(res.codigo, 'deploy_en_curso');
    assert.equal(quitados, 0);
    assert.equal(col.docs.length, 1);
});

test('borrado: relee adentro del candado (si ya no existe, 404) y en modo lectura no toca nada', async () => {
    const { r } = await registroConMongo();
    const { record } = await pedido(r);
    const borrar = () => borrarServidor({ registro: r, serverId: record.id, enDeploy: () => false, quitarRecursos: async () => {} });
    const [a, b] = await Promise.all([borrar(), borrar()]);
    assert.equal(a, null);
    assert.equal(b.status, 404);

    const archivo = path.join(dir, `lectura-${++n}.json`);
    fs.writeFileSync(archivo, JSON.stringify({ 'uid-a': { servers: [srv('srv-1')] } }));
    const lectura = crearRegistro({ conectar: async () => { throw new Error('caído'); }, archivo, log: logMudo, reintentoMs: 0 });
    await lectura.iniciar();
    let quitados = 0;
    await assert.rejects(borrarServidor({ registro: lectura, serverId: 'srv-1', enDeploy: () => false, quitarRecursos: async () => { quitados++; } }), SoloLectura);
    assert.equal(quitados, 0);
});

test('auditoría del borrado: separa quién borró del dueño y marca si fue staff', () => {
    const s = srv('srv-1', { host: 'vps-1', port: 25566, suscripcion_id: 12 });
    assert.deepEqual(datosAuditoriaBorrado({ actorUid: 'uid-a', duenoUid: 'uid-a', srv: s }),
        { dueno_uid: 'uid-a', por_staff: false, suscripcion_id: 12, host: 'vps-1', port: 25566 });
    assert.equal(datosAuditoriaBorrado({ actorUid: 'uid-admin', duenoUid: 'uid-a', srv: s }).por_staff, true);
    assert.deepEqual(datosAuditoriaBorrado({ actorUid: 'uid-a', duenoUid: 'uid-a', srv: undefined }),
        { dueno_uid: 'uid-a', por_staff: false, suscripcion_id: null, host: null, port: null });
});

test('auditoría del borrado: server.js la registra solo después de borrar, con req.uid como actor', () => {
    const codigo = fs.readFileSync(path.join(__dirname, '..', 'server.js'), 'utf8');
    const ruta = codigo.slice(codigo.indexOf("app.post('/api/project/delete'"), codigo.indexOf("app.post('/api/project/clone'"));
    const llamada = "registrarAuditoria('server.deleted', req.uid, serverId, datosAuditoriaBorrado({ actorUid: req.uid, duenoUid: uid, srv: req.servidor.srv }))";
    assert.equal(ruta.split("registrarAuditoria('server.deleted'").length - 1, 1);
    assert.ok(ruta.includes(llamada));
    assert.ok(ruta.indexOf('if (r) return') < ruta.indexOf(llamada), 'la auditoría va después de descartar errores');
});

// --- Puerto por (host, port) ---

test('puerto: 25565 si el host no tiene servidores; si ya hay uno, el siguiente libre de ese host', async () => {
    const { r } = await registroConMongo();
    const k = { n: 0 };
    assert.equal((await pedido(r, { k })).record.port, 25565);
    assert.equal((await pedido(r, { k })).record.port, 25566);
    // puertoLibre por host: un hueco se reutiliza; otro host empieza en 25565
    const db = { u: { servers: [srv('a', { port: 25565, host: 'h1' }), srv('b', { port: 25567, host: 'h1' }), srv('c', { port: 25565, host: 'h2' })] } };
    assert.equal(puertoLibre(db, s => s.host === 'h1'), 25566);
    assert.equal(puertoLibre(db, s => s.host === 'h3'), 25565);
    assert.equal(puertoLibre(db), 25566); // sin filtro, como antes: todos los hosts
});

test('índice único (host, port): el mismo puerto en dos hosts está permitido, repetido en un host no', async () => {
    const { r, col } = await registroConMongo();
    assert.equal(col.indices.some(i => i.opciones.name === 'puerto_unico'), false);
    await r.insertar('u1', srv('srv-1', { port: 25565, host: 'vps-1' }));
    await r.insertar('u2', srv('srv-2', { port: 25565, host: 'vps-2' }));
    await assert.rejects(r.insertar('u3', srv('srv-3', { port: 25565, host: 'vps-1' })), (e) => e.code === 11000);
    assert.equal(r.cantidad(), 2);
});

test('el índice viejo puerto_unico se reemplaza al conectar', async () => {
    const col = coleccionFalsa();
    await col.createIndex({ port: 1 }, { unique: true, name: 'puerto_unico', partialFilterExpression: { port: { $type: 'number' } } });
    const r = crearRegistro({ conectar: async () => col, archivo: path.join(dir, `idx-${++n}.json`), log: logMudo, reintentoMs: 0 });
    await r.iniciar();
    assert.deepEqual(col.indices.map(i => i.opciones.name), ['id_unico', 'host_puerto_unico', 'por_dueno']);
});

test('varios hosts: la reserva elige el de más RAM libre, cada uno con su rango de puertos, y salta al otro si no entra', async () => {
    const { r } = await registroConMongo();
    const hosts = [HOST('vps-1', 4096), HOST('vps-2', 3072)];
    const k = { n: 0 };
    const a = await pedido(r, { hosts, k, mem: 2048, uid: 'a' }); // vps-1 (4096 libres)
    const b = await pedido(r, { hosts, k, mem: 2048, uid: 'b' }); // vps-2 (3072 > 2048)
    const c = await pedido(r, { hosts, k, mem: 2048, uid: 'c' }); // vps-1 (2048 libres)
    const d = await pedido(r, { hosts, k, mem: 2048, uid: 'd' }); // no entra en ninguno
    assert.deepEqual([a, b, c].map(x => [x.record.host, x.record.port]), [['vps-1', 25565], ['vps-2', 25565], ['vps-1', 25566]]);
    assert.equal(d.rechazo.codigo, 'sin_capacidad');
    // el cupo de la cuenta no depende del host: se rechaza sin probar los demás
    const e = await pedido(r, { hosts, k, uid: 'a', max: 1 });
    assert.equal(e.rechazo.codigo, 'cupo_agotado');
    assert.deepEqual(ordenarPorLibre({ db: {}, hosts }).map(h => h.id), ['vps-1', 'vps-2']);
});

test('sin recorte con varios hosts: el plan que no entra en la RAM vendible de un host va al otro; si no entra en ninguno, sin_capacidad', async () => {
    const { r } = await registroConMongo();
    const k = { n: 0 };
    // vps-chica tiene más RAM libre (se prueba primero) pero no le entran 11264 enteros
    const a = await pedido(r, { hosts: [HOST('vps-chica', 10917), HOST('vps-12', 11264)], k, mem: 11264, uid: 'a' });
    assert.equal(a.record.host, 'vps-12');
    const b = await pedido(r, { hosts: [HOST('vps-chica', 10917)], k, mem: 11264, uid: 'b' });
    assert.equal(b.rechazo.codigo, 'sin_capacidad');
    assert.equal(b.rechazo.status, 503);
});

// --- Conexión directa y entorno ---

test('host con IP pública: red directa, bind a esa IP; sin IP pública, playit. Servidores viejos sin red: playit', () => {
    const [h] = hostsDesdeEntorno({ NODE_HOST_ID: 'vps-1', PUBLIC_IP: '203.0.113.10', NODE_RAM_MB: '7941' }, { ramMb: 1, cpu: 4 });
    assert.deepEqual({ id: h.id, ip: h.ipPublica, bind: h.ipBind, red: h.red }, { id: 'vps-1', ip: '203.0.113.10', bind: '203.0.113.10', red: 'directa' });
    const [sin] = hostsDesdeEntorno({}, { ramMb: 4096, cpu: 2 });
    assert.deepEqual({ id: sin.id, ip: sin.ipPublica, red: sin.red }, { id: 'local', ip: null, red: 'playit' });
    assert.equal(hostsDesdeEntorno({ PUBLIC_IP: '203.0.113.10', MC_BIND_IP: '10.0.0.5' }, { ramMb: 1, cpu: 1 })[0].ipBind, '10.0.0.5');
    assert.throws(() => hostsDesdeEntorno({ PUBLIC_IP: 'no-es-ip' }, { ramMb: 1, cpu: 1 }), /PUBLIC_IP/);
    assert.equal(redDe({}), 'playit');
    assert.equal(redDe({ red: 'directa' }), 'directa');
});

test('servidores nuevos: ONLINE_MODE=TRUE', () => {
    const env = getServerEnv({ edition: 'java', software: 'paper', version: 'LATEST' }, 25565, { maxPlayers: 4, heapMb: 6144 });
    assert.ok(env.includes('ONLINE_MODE=TRUE'));
    assert.ok(!env.includes('ONLINE_MODE=FALSE'));
    assert.ok(env.includes('MAX_MEMORY=6144M'));
});

// --- Límites de Redstone ---

const REDSTONE = { nombre: 'redstone', memoria_mb: 7168, heap_mb: 6144, cpu_cores: 2, almacenamiento_gb: 20, max_jugadores: 4 };

test('Redstone: contenedor de 7 GB con heap de 6 GB, 2 vCPU y 4 jugadores', () => {
    const l = limitesDePlan(REDSTONE, { utilMb: 64000, cpu: 4 });
    assert.deepEqual({ mem: l.memoryMb, heap: l.heapMb, cpu: l.cpuCores, jugadores: l.maxPlayers }, { mem: 7168, heap: 6144, cpu: 2, jugadores: 4 });
});

test('Redstone en la VPS (7941 MB): con la reserva por defecto (1024) no entran 7 GB; con NODE_RAM_RESERVA_MB=768 sí', () => {
    const porDefecto = capacidadDelNodo({}, { ramMb: 7941, cpu: 4 });
    const recortado = limitesDePlan(REDSTONE, porDefecto);
    assert.equal(recortado.memoryMb, 6917); // se recorta al tope del host
    assert.equal(recortado.heapMb, 6144);   // el heap sigue entrando (deja 773 MB fuera)
    const ajustado = capacidadDelNodo({ NODE_RAM_RESERVA_MB: '768' }, { ramMb: 7941, cpu: 4 });
    assert.equal(limitesDePlan(REDSTONE, ajustado).memoryMb, 7168);
    // y entra exactamente uno: el segundo Redstone ya no
    const db = { a: { servers: [srv('r1', { limits: { memoryMb: 7168, cpuCores: 2 } })] } };
    const plan = { ...REDSTONE, servidores_max: 1 };
    assert.equal(evaluarDespliegue({ db: {}, uid: 'a', plan, limites: { memoryMb: 7168, cpuCores: 2 }, nodo: ajustado }), null);
    assert.equal(evaluarDespliegue({ db, uid: 'b', plan, limites: { memoryMb: 7168, cpuCores: 2 }, nodo: ajustado }).codigo, 'sin_capacidad');
});

test('heap: sin heap_mb del plan, 80 %; un heap_mb que no deja margen se recorta; basura se ignora', () => {
    assert.equal(limitesDePlan({ memoria_mb: 4096, cpu_cores: 1 }, { utilMb: 64000, cpu: 4 }).heapMb, 3276);
    assert.equal(limitesDePlan({ memoria_mb: 4096, heap_mb: 4096, cpu_cores: 1 }, { utilMb: 64000, cpu: 4 }).heapMb, 4096 - 768);
    assert.equal(limitesDePlan({ memoria_mb: 4096, heap_mb: 'x', cpu_cores: 1 }, { utilMb: 64000, cpu: 4 }).heapMb, 3276);
    assert.equal(limitesDePlan({ memoria_mb: 4096, heap_mb: 100, cpu_cores: 1 }, { utilMb: 64000, cpu: 4 }).heapMb, 3276);
});

test('sin sobreventa de CPU: la suma de vCPU de los servidores no supera la del host', () => {
    const nodo = capacidadDelNodo({ NODE_RAM_MB: '64000', NODE_CPU: '4' }, { ramMb: 1, cpu: 1 });
    const db = { a: { servers: [srv('r1', { limits: { memoryMb: 1024, cpuCores: 2 } }), srv('r2', { limits: { memoryMb: 1024, cpuCores: 2 } })] } };
    assert.equal(evaluarDespliegue({ db, uid: 'b', plan: { memoria_mb: 1024, cpu_cores: 1, servidores_max: 1 }, limites: { memoryMb: 1024, cpuCores: 1 }, nodo }).codigo, 'sin_capacidad');
});

// --- Limpiador ---

test('limpiador: plazos (deploying > 30 min, error > 15 min) y el flag para apagarlo', () => {
    const ahora = Date.parse('2026-12-11T12:00:00Z');
    const hace = (min) => new Date(ahora - min * MIN).toISOString();
    assert.equal(motivoAtascado({ status: 'deploying', createdAt: hace(29) }, ahora), null);
    assert.match(motivoAtascado({ status: 'deploying', createdAt: hace(31) }, ahora), /deploying/);
    assert.equal(motivoAtascado({ status: 'error', createdAt: hace(60), errorAt: hace(14) }, ahora), null);
    assert.match(motivoAtascado({ status: 'error', createdAt: hace(60), errorAt: hace(16) }, ahora), /error/);
    assert.match(motivoAtascado({ status: 'error', createdAt: hace(16) }, ahora), /error/); // viejo, sin errorAt
    assert.equal(motivoAtascado({ status: 'running', createdAt: hace(600) }, ahora), null);
    assert.equal(motivoAtascado({ status: 'deploying', createdAt: 'basura' }, ahora), null);
    assert.equal(opcionesDesdeEntorno({}).activo, true);
    assert.equal(opcionesDesdeEntorno({ LIMPIADOR_ATASCADOS: 'false' }).activo, false);
    assert.equal(opcionesDesdeEntorno({ LIMPIADOR_DEPLOY_MIN: '45', LIMPIADOR_ERROR_MIN: '0' }).deployMin, 45);
    assert.equal(opcionesDesdeEntorno({ LIMPIADOR_ERROR_MIN: '0' }).errorMin, 15);
});

test('limpiador: marca fallido, detiene el contenedor, audita y libera RAM, CPU y cupo (el puerto se conserva)', async () => {
    const { r, col } = await registroConMongo();
    const ahora = Date.now();
    const hace = (min) => new Date(ahora - min * MIN).toISOString();
    await r.insertar('uid-a', srv('srv-colgado', { status: 'deploying', createdAt: hace(40), host: 'vps-1', port: 25565 }));
    await r.insertar('uid-b', srv('srv-error', { status: 'error', createdAt: hace(60), errorAt: hace(20), host: 'vps-1', port: 25566 }));
    await r.insertar('uid-c', srv('srv-nuevo', { status: 'deploying', createdAt: hace(5), host: 'vps-1', port: 25567 }));
    await r.insertar('uid-d', srv('srv-ok', { status: 'running', createdAt: hace(600), host: 'vps-1', port: 25568 }));
    const detenidos = [];
    const auditoria = [];
    const l = crearLimpiador({ registro: r, log: logMudo, reloj: () => ahora, detener: async (s) => { detenidos.push(s.id); }, auditar: (...a) => auditoria.push(a) });
    assert.deepEqual((await l.pasada()).sort(), ['srv-colgado', 'srv-error']);
    assert.deepEqual(detenidos.sort(), ['srv-colgado', 'srv-error']);
    assert.deepEqual(auditoria.map(a => [a[0], a[1], a[2]]).sort(), [['server.deploy.stuck_failed', 'uid-a', 'srv-colgado'], ['server.deploy.stuck_failed', 'uid-b', 'srv-error']]);
    const enMongo = Object.fromEntries(col.docs.map(d => [d.id, d]));
    assert.equal(enMongo['srv-colgado'].status, 'fallido');
    assert.equal(enMongo['srv-colgado'].estadoPrevio, 'deploying');
    assert.ok(enMongo['srv-error'].fallidoAt);
    assert.equal(enMongo['srv-nuevo'].status, 'deploying');
    // cupo, RAM y CPU liberados; el puerto no
    const db = r.comoDB();
    assert.deepEqual(asignado(db), { ramMb: 4096, cpu: 2, servidores: 2 });
    const plan = { memoria_mb: 1024, cpu_cores: 1, servidores_max: 1 };
    assert.equal(evaluarDespliegue({ db, uid: 'uid-a', plan, limites: { memoryMb: 1024, cpuCores: 1 }, nodo: { utilMb: 64000, cpu: 16 } }), null);
    assert.equal(puertoLibre(db, s => s.host === 'vps-1'), 25569);
    // una segunda pasada no vuelve a tocar nada
    assert.deepEqual(await l.pasada(), []);
});

test('limpiador: si detener falla igual queda fallido y la auditoría lo registra; en modo lectura no hace nada', async () => {
    const { r } = await registroConMongo();
    await r.insertar('uid-a', srv('srv-1', { status: 'deploying', createdAt: new Date(Date.now() - 31 * MIN).toISOString() }));
    const auditoria = [];
    const l = crearLimpiador({ registro: r, log: logMudo, detener: async () => { throw new Error('motor no responde'); }, auditar: (...a) => auditoria.push(a) });
    assert.deepEqual(await l.pasada(), ['srv-1']);
    assert.equal(r.ubicar('srv-1').srv.status, 'fallido');
    assert.equal(auditoria[0][3].errorDetener, 'motor no responde');

    const lectura = { modo: () => 'lectura', comoDB: () => { throw new Error('no debería leer'); } };
    assert.deepEqual(await crearLimpiador({ registro: lectura, detener: async () => {} }).pasada(), []);
});

test('limpiador contra borrado concurrente: relee con el candado y no marca un servidor que ya se borró', async () => {
    const { r } = await registroConMongo({ demoraMs: 20 });
    await r.insertar('uid-a', srv('srv-1', { status: 'deploying', createdAt: new Date(Date.now() - 31 * MIN).toISOString() }));
    const detenidos = [];
    const l = crearLimpiador({ registro: r, log: logMudo, detener: async (s) => { detenidos.push(s.id); } });
    const borrado = borrarServidor({ registro: r, serverId: 'srv-1', enDeploy: () => false, quitarRecursos: async () => {} }); // toma el candado primero
    const [res, marcados] = await Promise.all([borrado, l.pasada()]);
    assert.equal(res, null);
    assert.deepEqual(marcados, []);
    assert.deepEqual(detenidos, []);
    assert.equal(r.cantidad(), 0);
});
