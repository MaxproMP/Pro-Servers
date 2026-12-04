'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const d = require('../lib/despliegue');

const LIMITES = { maxPlayers: 10, heapMb: 1024 };
const base = { edition: 'java', version: 'LATEST', projectName: 'Mi Server' };
const sinKey = env => env.every(l => !l.startsWith('CF_API_KEY='));

function conEnv(vars, fn) {
    const antes = {};
    for (const k of Object.keys(vars)) { antes[k] = process.env[k]; if (vars[k] == null) delete process.env[k]; else process.env[k] = vars[k]; }
    try { return fn(); } finally {
        for (const k of Object.keys(antes)) { if (antes[k] === undefined) delete process.env[k]; else process.env[k] = antes[k]; }
    }
}

test('un contenedor normal nunca recibe CF_API_KEY', () => conEnv({ CURSEFORGE_API_KEY: 'clave-ficticia-test', SERVER_PACK_HABILITADO: null }, () => {
    for (const software of ['vanilla', 'paper', 'forge', 'fabric']) {
        assert.equal(d.validarPedidoDeploy({ ...base, software }), null, software);
        assert.ok(sinKey(d.getServerEnv({ ...base, software }, 25565, LIMITES)), software);
    }
    assert.ok(sinKey(d.getServerEnv({ ...base, software: 'modrinth', modrinthSlug: 'pack' }, 25565, LIMITES)));
    assert.ok(sinKey(d.getServerEnv({ edition: 'bedrock', software: 'bedrock', version: 'LATEST' }, 19132, LIMITES)));
}));

test('Server Pack sin el flag: el pedido se rechaza con "no disponible" y el entorno no lleva la key', () => conEnv({ CURSEFORGE_API_KEY: 'clave-ficticia-test', SERVER_PACK_HABILITADO: null }, () => {
    const pedido = { ...base, software: 'Server Pack', cfSlug: 'all-the-mods-9' };
    assert.equal(d.serverPackHabilitado(), false);
    assert.equal(d.validarPedidoDeploy(pedido), d.SERVER_PACK_NO_DISPONIBLE);
    assert.match(d.SERVER_PACK_NO_DISPONIBLE, /no está disponible por ahora/);
    assert.ok(sinKey(d.getServerEnv(pedido, 25565, LIMITES)));
    for (const v of ['false', '1', 'yes', '']) {
        conEnv({ SERVER_PACK_HABILITADO: v }, () => assert.equal(d.validarPedidoDeploy(pedido), d.SERVER_PACK_NO_DISPONIBLE, v));
    }
}));

test('con SERVER_PACK_HABILITADO=true el flujo original sigue intacto (para reactivarlo más adelante)', () => conEnv({ CURSEFORGE_API_KEY: 'clave-ficticia-test', SERVER_PACK_HABILITADO: 'true' }, () => {
    const pedido = { ...base, software: 'Server Pack', cfSlug: 'all-the-mods-9' };
    assert.equal(d.validarPedidoDeploy(pedido), null);
    const env = d.getServerEnv(pedido, 25565, LIMITES);
    assert.ok(env.includes('TYPE=AUTO_CURSEFORGE'));
    assert.ok(!sinKey(env));
    assert.equal(d.validarPedidoDeploy({ ...pedido, cfSlug: '../x' }), 'Modpack de CurseForge inválido.');
}));

// --- Zona de Hielo por reembolso (aplicarCongelado) ---
const srv = (id, extra = {}) => ({ id, ...extra });

test('congelar por reembolso marca el motivo en todos (también en los ya congelados) y es idempotente', () => {
    const servers = [srv('a'), srv('b', { frozen: true, frozenMotivo: 'manual' })];
    const ahora = new Date('2026-12-03T12:00:00Z'); // día de congelado (Zona de Hielo): se fija una sola vez
    const tocados = d.aplicarCongelado(servers, true, 'reembolso', { ahora });
    const desde = ahora.toISOString();
    assert.deepEqual(servers, [srv('a', { frozen: true, frozenAt: desde, frozenMotivo: 'reembolso' }), srv('b', { frozen: true, frozenMotivo: 'reembolso', frozenAt: desde })]);
    assert.equal(tocados.length, 2); // detener uno ya detenido es inocuo (Docker responde 304)
    const copia = JSON.stringify(servers);
    d.aplicarCongelado(servers, true, 'reembolso', { ahora: new Date('2026-12-09T12:00:00Z') });
    assert.equal(JSON.stringify(servers), copia);
});

test('hallazgo: staff congela, admin reembolsa, staff descongela con conservarReembolso → sigue congelado', () => {
    const servers = [srv('a')];
    d.aplicarCongelado(servers, true);                       // Zona de Hielo del staff → 'manual'
    d.aplicarCongelado(servers, true, 'reembolso');          // reembolso desde el Panel Admin
    const tocados = d.aplicarCongelado(servers, false, null, { conservarReembolso: true }); // staff saca de Zona de Hielo
    assert.deepEqual(tocados, []);
    assert.equal(servers[0].frozen, true);
});

test('descongelar por reembolso solo libera lo que congeló el reembolso; lo congelado a mano sigue congelado', () => {
    const servers = [srv('a', { frozen: true, frozenMotivo: 'reembolso' }), srv('b', { frozen: true, frozenMotivo: 'manual' }), srv('c', { frozen: true }), srv('d')];
    const tocados = d.aplicarCongelado(servers, false, 'reembolso'); // 'b' y 'c' son congelados a mano: siguen así
    assert.deepEqual(tocados.map(s => s.id), ['a']);
    assert.deepEqual(servers.map(s => !!s.frozen), [false, true, true, false]);
    assert.equal(servers[0].frozenMotivo, undefined);
    assert.deepEqual(d.aplicarCongelado(servers, false, 'reembolso'), []); // idempotente
});

test('sin motivo (staff y vencimiento) congela y descongela todo, como siempre', () => {
    const servers = [srv('a'), srv('b', { frozen: true, frozenMotivo: 'manual' })];
    assert.equal(d.aplicarCongelado(servers, true).length, 2);
    assert.ok(servers.every(s => s.frozen && s.frozenMotivo === 'manual'));
    assert.equal(d.aplicarCongelado(servers, false).length, 2);
    assert.ok(servers.every(s => !s.frozen && s.frozenMotivo === undefined));
});

test('el staff congelando encima de un reembolso no pierde el motivo reembolso', () => {
    const servers = [srv('a', { frozen: true, frozenMotivo: 'reembolso' }), srv('b')];
    d.aplicarCongelado(servers, true);
    assert.deepEqual(servers.map(s => s.frozenMotivo), ['reembolso', 'manual']);
});

test('descongelado del staff con conservarReembolso: lo de reembolso sigue congelado, lo demás se libera', () => {
    const servers = [srv('a', { frozen: true, frozenMotivo: 'reembolso' }), srv('b', { frozen: true, frozenMotivo: 'manual' }), srv('c', { frozen: true })];
    const tocados = d.aplicarCongelado(servers, false, null, { conservarReembolso: true });
    assert.deepEqual(tocados.map(s => s.id), ['b', 'c']);
    assert.deepEqual(servers.map(s => !!s.frozen), [true, false, false]);
    assert.equal(servers[0].frozenMotivo, 'reembolso');
});

test('descongelado del staff sin conservarReembolso (cuenta con plan vigente) libera también lo de reembolso', () => {
    const servers = [srv('a', { frozen: true, frozenMotivo: 'reembolso' }), srv('b', { frozen: true, frozenMotivo: 'manual' })];
    assert.equal(d.aplicarCongelado(servers, false, null, { conservarReembolso: false }).length, 2);
    assert.ok(servers.every(s => !s.frozen && s.frozenMotivo === undefined));
});
