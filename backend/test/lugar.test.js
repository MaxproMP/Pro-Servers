'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const { hayLugar } = require('../lib/lugar');

// La VPS de hoy: 7941 MB con reserva 768 → 7173 vendibles, 4 vCPU.
const HOST = (id, utilMb = 7173, cpu = 4) => ({ id, capacidad: { utilMb, cpu } });
const REDSTONE = { memoria_mb: 7168, cpu_cores: 2 };
const HIERRO = { memoria_mb: 11264, cpu_cores: 6 };
const srv = (id, memoryMb, cpuCores, extra = {}) => ({ id, limits: { memoryMb, cpuCores }, ...extra });

test('host vacío: Redstone entra; un plan más grande que la RAM vendible no (sin recortarlo)', () => {
    assert.equal(hayLugar({ db: {}, uid: 'nuevo', plan: REDSTONE, hosts: [HOST('local')] }), true);
    assert.equal(hayLugar({ db: {}, uid: 'nuevo', plan: HIERRO, hosts: [HOST('local', 7173, 8)] }), false);
    assert.equal(hayLugar({ db: {}, uid: null, plan: HIERRO, hosts: [HOST('vps-12', 11264, 6)] }), true);
});

test('host lleno: un cliente nuevo no entra; el dueño del servidor que lo llena sí (renovar reemplaza, no suma)', () => {
    const db = { ceo: { servers: [srv('srv-1', 7168, 2)] } };
    const hosts = [HOST('local')];
    assert.equal(hayLugar({ db, uid: 'otro', plan: REDSTONE, hosts }), false);
    assert.equal(hayLugar({ db, uid: null, plan: REDSTONE, hosts }), false);
    assert.equal(hayLugar({ db, uid: 'ceo', plan: REDSTONE, hosts }), true);
    // pero si pasa a un plan que no entra en ese host, no
    assert.equal(hayLugar({ db, uid: 'ceo', plan: HIERRO, hosts }), false);
});

test('la CPU también cuenta, y un servidor fallido ya no ocupa', () => {
    const db = { a: { servers: [srv('s1', 1024, 3)] }, b: { servers: [srv('s2', 4096, 2, { status: 'fallido' })] } };
    assert.equal(hayLugar({ db, uid: 'c', plan: { memoria_mb: 1024, cpu_cores: 2 }, hosts: [HOST('local')] }), false);
    assert.equal(hayLugar({ db, uid: 'c', plan: { memoria_mb: 4096, cpu_cores: 1 }, hosts: [HOST('local')] }), true);
});

test('varios hosts: un cliente nuevo entra en cualquiera; uno con servidores, solo en el host donde están', () => {
    const db = { a: { servers: [srv('s1', 7168, 2, { host: 'vps-1' })] } };
    const hosts = [HOST('vps-1'), HOST('vps-2')];
    assert.equal(hayLugar({ db, uid: 'b', plan: REDSTONE, hosts }), true); // vps-2 libre
    const lleno = { ...db, x: { servers: [srv('s2', 7168, 2, { host: 'vps-2' })] } };
    assert.equal(hayLugar({ db: lleno, uid: 'b', plan: REDSTONE, hosts }), false);
    assert.equal(hayLugar({ db: lleno, uid: 'a', plan: REDSTONE, hosts }), true);
    // dos servidores del mismo cliente en un host: el plan nuevo se aplica a los dos
    const dos = { a: { servers: [srv('s1', 2048, 1, { host: 'vps-1' }), srv('s3', 2048, 1, { host: 'vps-1' })] } };
    assert.equal(hayLugar({ db: dos, uid: 'a', plan: { memoria_mb: 3072, cpu_cores: 1 }, hosts }), true);
    assert.equal(hayLugar({ db: dos, uid: 'a', plan: REDSTONE, hosts }), false);
    assert.equal(hayLugar({ db: {}, uid: 'a', plan: REDSTONE, hosts: [] }), false);
});

test('GET /api/capacidad: solo Laravel (verificarCerebro), valida la entrada y usa hayLugar', () => {
    const codigo = fs.readFileSync(path.join(__dirname, '..', 'server.js'), 'utf8');
    const ruta = codigo.slice(codigo.indexOf("app.get('/api/capacidad'"));
    assert.match(ruta, /^app\.get\('\/api\/capacidad', verificarCerebro,/);
    const cuerpo = ruta.slice(0, ruta.indexOf('\n});'));
    assert.match(cuerpo, /status\(422\)/);
    assert.match(cuerpo, /hayLugar\(/);
});
