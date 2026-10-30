'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { crearManejadorBot, crearListadorBot } = require('../lib/botservidor');

const SECRETO = 'secreto-de-prueba';
const DUENO_DISCORD = '111111111111111111';
const OTRO_DISCORD = '222222222222222222';
const SIN_VINCULO = '333333333333333333';

function montar({ srv = { id: 'srv-1', name: 'prueba', edition: 'java' }, permitir = () => true } = {}) {
    const llamadas = { acciones: [], comandos: [], auditoria: [] };
    const manejador = crearManejadorBot({
        secreto: SECRETO,
        permitir,
        resolverUid: async (d) => ({ [DUENO_DISCORD]: 'uid-dueno', [OTRO_DISCORD]: 'uid-otro' })[d] || null,
        ubicarServidor: (id) => (id === 'srv-1' ? { uid: 'uid-dueno', srv } : null),
        acciones: Object.fromEntries(['iniciar', 'detener', 'reiniciar'].map((a) => [a, async (id) => { llamadas.acciones.push([a, id]); return { message: `${a} ok` }; }])),
        comando: async (id, s, texto) => { llamadas.comandos.push(texto); return 'hecho'; },
        estado: async () => 'running',
        auditar: async (...a) => { llamadas.auditoria.push(a); },
    });
    const pedir = async (body, secreto = SECRETO) => {
        let status, cuerpo;
        const res = { status(c) { status = c; return this; }, json(b) { cuerpo = b; return this; } };
        await manejador({ headers: { 'x-daemon-secret': secreto }, body }, res);
        return { status, cuerpo };
    };
    return { pedir, llamadas };
}
const base = { discordId: DUENO_DISCORD, serverId: 'srv-1', accion: 'iniciar' };

test('el dueño correcto puede iniciar, detener, reiniciar, op y deop', async () => {
    const { pedir, llamadas } = montar();
    for (const accion of ['iniciar', 'detener', 'reiniciar']) assert.equal((await pedir({ ...base, accion })).status, 200);
    assert.deepEqual(llamadas.acciones.map((a) => a[0]), ['iniciar', 'detener', 'reiniciar']);
    assert.equal((await pedir({ ...base, accion: 'op', nick: 'Max_Pro' })).status, 200);
    assert.equal((await pedir({ ...base, accion: 'deop', nick: 'Max_Pro' })).status, 200);
    assert.deepEqual(llamadas.comandos, ['op Max_Pro', 'deop Max_Pro']);
    assert.equal(llamadas.auditoria.length, 5);
    assert.ok(llamadas.auditoria.every(([ev, actor, srv, p]) => ev.startsWith('bot.servidor.') && actor === DUENO_DISCORD && srv === 'srv-1' && p.resultado === 'ok'));
});

test('otro cliente recibe 403 y no se ejecuta nada', async () => {
    const { pedir, llamadas } = montar();
    const r = await pedir({ ...base, discordId: OTRO_DISCORD, accion: 'detener' });
    assert.equal(r.status, 403);
    assert.deepEqual(llamadas.acciones, []);
    assert.equal(llamadas.auditoria[0][3].resultado, 'denegado:ajeno');
});

test('discord_id no vinculado recibe 403', async () => {
    const { pedir, llamadas } = montar();
    assert.equal((await pedir({ ...base, discordId: SIN_VINCULO })).status, 403);
    assert.deepEqual(llamadas.acciones, []);
});

test('secreto incorrecto o ausente recibe 403 antes de mirar nada', async () => {
    const { pedir, llamadas } = montar();
    assert.equal((await pedir(base, 'otro')).status, 403);
    assert.equal((await pedir(base, '')).status, 403);
    assert.deepEqual(llamadas.acciones, []);
    assert.deepEqual(llamadas.auditoria, []);
});

test('servidor inexistente recibe 404', async () => {
    const { pedir } = montar();
    assert.equal((await pedir({ ...base, serverId: 'srv-nope' })).status, 404);
});

test('nick inválido recibe 400 y no llega a la consola', async () => {
    const { pedir, llamadas } = montar();
    for (const nick of ['ab', 'a'.repeat(17), 'Max Pro', 'x;stop', 'a\nstop', '', undefined, 'ñandú']) {
        assert.equal((await pedir({ ...base, accion: 'op', nick })).status, 400, `nick ${JSON.stringify(nick)}`);
    }
    assert.deepEqual(llamadas.comandos, []);
});

test('entradas inválidas reciben 400', async () => {
    const { pedir } = montar();
    assert.equal((await pedir({ ...base, accion: 'consola' })).status, 400);
    assert.equal((await pedir({ ...base, discordId: 'abc' })).status, 400);
    assert.equal((await pedir({ ...base, serverId: '../etc' })).status, 400);
});

test('servidor congelado recibe 423 y Bedrock no admite op', async () => {
    const congelado = montar({ srv: { id: 'srv-1', edition: 'java', frozen: true } });
    assert.equal((await congelado.pedir(base)).status, 423);
    assert.deepEqual(congelado.llamadas.acciones, []);
    const bedrock = montar({ srv: { id: 'srv-1', edition: 'bedrock' } });
    assert.equal((await bedrock.pedir({ ...base, accion: 'op', nick: 'Max_Pro' })).status, 422);
    assert.equal((await bedrock.pedir(base)).status, 200); // iniciar sí funciona en Bedrock
});

test('el límite de tasa corta con 429', async () => {
    const { pedir } = montar({ permitir: () => false });
    assert.equal((await pedir(base)).status, 429);
});

test('si el servidor está detenido, op responde 409 claro', async () => {
    const m = crearManejadorBot({
        secreto: SECRETO, permitir: () => true, resolverUid: async () => 'u', auditar: async () => {},
        ubicarServidor: () => ({ uid: 'u', srv: { edition: 'java' } }), acciones: {},
        comando: async () => { const e = new Error('x'); e.statusCode = 409; throw e; },
    });
    let status;
    await m({ headers: { 'x-daemon-secret': SECRETO }, body: { ...base, accion: 'op', nick: 'Max_Pro' } }, { status(c) { status = c; return this; }, json() { return this; } });
    assert.equal(status, 409);
});

test('el listado devuelve solo id, nombre y edición del dueño; 403 sin vínculo o sin secreto', async () => {
    const l = crearListadorBot({
        secreto: SECRETO,
        resolverUid: async (d) => (d === DUENO_DISCORD ? 'u1' : null),
        listarServidores: () => [{ id: 'a', name: 'uno', edition: 'java', email: 'x@y.z', members: [1] }],
    });
    const llamar = async (body, sec = SECRETO) => { let st, c; await l({ headers: { 'x-daemon-secret': sec }, body }, { status(x) { st = x; return this; }, json(b) { c = b; return this; } }); return { st, c }; };
    const ok = await llamar({ discordId: DUENO_DISCORD });
    assert.equal(ok.c.servidores.length, 1);
    assert.deepEqual(Object.keys(ok.c.servidores[0]).sort(), ['edition', 'id', 'name']);
    assert.equal((await llamar({ discordId: SIN_VINCULO })).st, 403);
    assert.equal((await llamar({ discordId: DUENO_DISCORD }, 'mal')).st, 403);
});

test('estado: solo lee, informa running/frozen y respeta dueño y secreto', async () => {
    const { pedir, llamadas } = montar();
    const ok = await pedir({ ...base, accion: 'estado' });
    assert.deepEqual([ok.status, ok.cuerpo.estado], [200, 'running']);
    assert.deepEqual(llamadas.acciones, []);
    assert.deepEqual(llamadas.comandos, []);
    assert.equal((await pedir({ ...base, accion: 'estado', discordId: OTRO_DISCORD })).status, 403);
    assert.equal((await pedir({ ...base, accion: 'estado' }, 'mal')).status, 403);
    const congelado = montar({ srv: { id: 'srv-1', edition: 'java', frozen: true } });
    const r = await congelado.pedir({ ...base, accion: 'estado' });
    assert.deepEqual([r.status, r.cuerpo.estado], [200, 'frozen']);
});
