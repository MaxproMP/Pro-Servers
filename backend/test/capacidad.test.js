'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { capacidadDelNodo, asignado, evaluarDespliegue } = require('../lib/capacidad');

// Nodo de prueba: 8 GB de RAM con 1 GB reservado → 7168 MB vendibles; 4 vCPU.
const NODO = capacidadDelNodo({ NODE_RAM_MB: '8192', NODE_CPU: '4' }, { ramMb: 1, cpu: 1 });
const PLAN = { nombre: 'redstone', memoria_mb: 3072, cpu_cores: 1, servidores_max: 1 };
const LIMITES = { memoryMb: 3072, cpuCores: 1 };
const servidor = (id, extra = {}) => ({ id, limits: { memoryMb: 3072, cpuCores: 1 }, ...extra });
const evaluar = (db, uid, plan = PLAN, limites = LIMITES) => evaluarDespliegue({ db, uid, plan, limites, nodo: NODO });

test('la capacidad sale del entorno y, sin configurar, del host', () => {
    assert.deepEqual(NODO, { ramMb: 8192, cpu: 4, reservaMb: 1024, utilMb: 7168 });
    const host = capacidadDelNodo({}, { ramMb: 7931, cpu: 2 });
    assert.deepEqual(host, { ramMb: 7931, cpu: 2, reservaMb: 1024, utilMb: 6907 });
    assert.equal(capacidadDelNodo({ NODE_RAM_MB: '16384', NODE_RAM_RESERVA_MB: '3072' }, { ramMb: 1, cpu: 1 }).utilMb, 13312);
    assert.equal(capacidadDelNodo({ NODE_RAM_RESERVA_MB: '0' }, { ramMb: 4096, cpu: 2 }).utilMb, 4096);
    // valores basura: se ignoran y se usan los del host
    const roto = capacidadDelNodo({ NODE_RAM_MB: 'mucha', NODE_CPU: '-3', NODE_RAM_RESERVA_MB: 'x' }, { ramMb: 4096, cpu: 2 });
    assert.deepEqual(roto, { ramMb: 4096, cpu: 2, reservaMb: 1024, utilMb: 3072 });
});

test('sin plan (null, vacío o no objeto) se rechaza con 402 y no se usan valores por defecto', () => {
    for (const plan of [null, '', 'oro', 5, []]) {
        const r = evaluar({}, 'u1', plan);
        assert.equal(r?.status, 402, JSON.stringify(plan));
        assert.equal(r.codigo, 'plan_requerido');
    }
    // sin el campo plan en absoluto (el navegador no puede mandarlo: lo inyecta Laravel)
    assert.equal(evaluarDespliegue({ db: {}, uid: 'u1', limites: LIMITES, nodo: NODO })?.status, 402);
});

test('un plan sin RAM o CPU definidos se rechaza con 422', () => {
    assert.equal(evaluar({}, 'u1', { servidores_max: 1 })?.status, 422);
    assert.equal(evaluar({}, 'u1', { memoria_mb: 0, cpu_cores: 1, servidores_max: 1 })?.status, 422);
    assert.equal(evaluar({}, 'u1', { memoria_mb: 4096, cpu_cores: 0, servidores_max: 1 })?.status, 422);
});

test('un servidor por suscripción: el segundo da 409 con mensaje claro', () => {
    const db = { u1: { servers: [servidor('a')] } };
    const r = evaluar(db, 'u1');
    assert.equal(r.status, 409);
    assert.equal(r.codigo, 'cupo_agotado');
    assert.match(r.message, /1 servidor/);
    assert.equal(evaluar({}, 'u1'), null); // sin servidores: entra
});

test('el cupo crece con las suscripciones vigentes y se cuenta solo por cuenta', () => {
    const NODO = capacidadDelNodo({ NODE_RAM_MB: '65536', NODE_CPU: '16' }, { ramMb: 1, cpu: 1 }); // nodo grande: acá solo se prueba el cupo
    const evaluar = (db, uid, plan = PLAN) => evaluarDespliegue({ db, uid, plan, limites: LIMITES, nodo: NODO });
    const db = { u1: { servers: [servidor('a')] }, u2: { servers: [servidor('b')] } };
    assert.equal(evaluar(db, 'u1', { ...PLAN, servidores_max: 2 }), null);
    assert.equal(evaluar(db, 'u3'), null); // otra cuenta sin servidores no se ve afectada por el cupo de las demás
    assert.equal(evaluar({ u1: { servers: [servidor('a'), servidor('b')] } }, 'u1', { ...PLAN, servidores_max: 2 })?.status, 409);
    // sin servidores_max (Laravel viejo): cupo conservador de 1
    assert.equal(evaluar(db, 'u1', { nombre: 'x', memoria_mb: 3072, cpu_cores: 1 })?.status, 409);
});

test('dos servidores entran y el tercero no: 503 sin capacidad', () => {
    const db = {};
    for (const uid of ['u1', 'u2']) {
        assert.equal(evaluar(db, uid), null, uid);
        db[uid] = { servers: [servidor('s-' + uid)] };
    }
    const r = evaluar(db, 'u3');
    assert.equal(r.status, 503);
    assert.equal(r.codigo, 'sin_capacidad');
    assert.match(r.message, /Sin capacidad/);
    assert.deepEqual(asignado(db), { ramMb: 6144, cpu: 2, servidores: 2 });
});

test('la CPU también cuenta: aunque sobre RAM, sin CPU libre se rechaza', () => {
    const db = { u1: { servers: [servidor('a', { limits: { memoryMb: 1024, cpuCores: 4 } })] } };
    assert.equal(evaluar(db, 'u2')?.status, 503);
});

test('liberar un servidor (borrar) deja entrar a otro', () => {
    const db = { u1: { servers: [servidor('a')] }, u2: { servers: [servidor('b')] } };
    assert.equal(evaluar(db, 'u3')?.status, 503);
    db.u1.servers = []; // /api/project/delete lo saca de la lista
    assert.equal(evaluar(db, 'u3'), null);
    // y el que liberó puede volver a crear
    assert.equal(evaluar(db, 'u1'), null);
});

test('detenidos, congelados y en creación siguen ocupando capacidad (no se vende dos veces)', () => {
    for (const estado of [{ status: 'stopped' }, { status: 'deploying' }, { status: 'running' }, { frozen: true }, { status: 'error' }]) {
        const db = { u1: { servers: [servidor('a', estado)] }, u2: { servers: [servidor('b', estado)] } };
        assert.equal(evaluar(db, 'u3')?.status, 503, JSON.stringify(estado));
    }
});

test('servidores viejos sin límites guardados cuentan con la RAM por defecto en vez de ser gratis', () => {
    const db = { u1: { servers: [{ id: 'viejo' }, { id: 'viejo2' }, { id: 'viejo3' }] } }; // 3 x 2048 MB
    assert.deepEqual(asignado(db, 2048), { ramMb: 6144, cpu: 3, servidores: 3 });
    assert.equal(evaluar(db, 'u2')?.status, 503);
});

test('dos despliegues simultáneos: la sección crítica sin await deja pasar solo a uno', async () => {
    // Misma forma que crearServidor: leer + evaluar + reservar sin ceder el control; lo asíncrono viene después.
    const db = { a: { servers: [servidor('a1')] }, b: { servers: [servidor('b1')] } }; // quedan 1024 MB: no entra otro de 3072
    const nodoJusto = capacidadDelNodo({ NODE_RAM_MB: String(1024 + 3072 * 3), NODE_CPU: '8' }, { ramMb: 1, cpu: 1 }); // entran 3
    const crear = async (uid) => {
        const rechazo = evaluarDespliegue({ db, uid, plan: PLAN, limites: LIMITES, nodo: nodoJusto });
        if (rechazo) return rechazo.status;
        db[uid] = { servers: [servidor('s-' + uid)] }; // reserva (saveDB en el servidor real)
        await new Promise((r) => setTimeout(r, 5));    // el deploy real: pull de imágenes, etc.
        return 200;
    };
    const resultados = await Promise.all([crear('c'), crear('d'), crear('e')]);
    assert.deepEqual(resultados.sort(), [200, 503, 503]);
});

test('guardia estructural: crearServidor reserva capacidad, puerto y alta solo a través del candado del registro (lib/reserva.js)', () => {
    const fs = require('node:fs');
    const path = require('node:path');
    const fuente = fs.readFileSync(path.join(__dirname, '..', 'server.js'), 'utf8');
    const desde = fuente.indexOf('async function crearServidor');
    const hasta = fuente.indexOf('=== DEPLOY ASÍNCRONO ===', desde);
    assert.ok(desde > 0 && hasta > desde, 'no se encontró crearServidor');
    const codigo = fuente.slice(desde, hasta).replace(/\/\/.*$/gm, ''); // sin comentarios
    assert.match(codigo, /reservarServidor\(/);
    // Nada de la sección crítica puede hacerse por fuera del candado.
    assert.doesNotMatch(codigo, /evaluarDespliegue|puertoLibre|registro\.insertar|loadDB|saveDB/);
    const reserva = fs.readFileSync(path.join(__dirname, '..', 'lib', 'reserva.js'), 'utf8').replace(/\/\/.*$/gm, '');
    const dentro = reserva.slice(reserva.indexOf('registro.conCandado('));
    for (const paso of ['evaluarDespliegue', 'puertoLibre', 'registro.insertar']) assert.ok(dentro.includes(paso), `${paso} tiene que estar dentro del candado`);
});

test('sin recorte: si el plan pide más RAM que la vendible del host, sin_capacidad (503) en vez de crearlo achicado', () => {
    const hierro = { nombre: 'hierro', memoria_mb: 11264, heap_mb: 10240, cpu_cores: 6, servidores_max: 1 };
    const doce = capacidadDelNodo({ NODE_RAM_MB: '12288', NODE_CPU: '6' }, { ramMb: 1, cpu: 1 }); // 11264 vendibles
    const justo = evaluarDespliegue({ db: {}, uid: 'u1', plan: hierro, limites: { memoryMb: 11264, cpuCores: 6 }, nodo: doce });
    assert.equal(justo, null);
    // la VPS de 12 GB reporta menos que 12288 (p. ej. 11941): con la reserva por defecto quedan 10917 vendibles
    const real = capacidadDelNodo({}, { ramMb: 11941, cpu: 6 });
    const r = evaluarDespliegue({ db: {}, uid: 'u1', plan: hierro, limites: { memoryMb: real.utilMb, cpuCores: 6 }, nodo: real });
    assert.deepEqual([r?.status, r?.codigo], [503, 'sin_capacidad']);
    // un host vacío de 8 GB tampoco lo acepta, aunque los límites ya vinieran recortados
    assert.equal(evaluar({}, 'u1', hierro, { memoryMb: 7168, cpuCores: 1 })?.codigo, 'sin_capacidad');
    // el plan y el cupo se siguen evaluando antes
    assert.equal(evaluar({ u1: { servers: [servidor('s1')] } }, 'u1', hierro, { memoryMb: 7168, cpuCores: 1 })?.codigo, 'cupo_agotado');
});
