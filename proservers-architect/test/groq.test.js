'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { pedirPlan, errorSeguro } = require('../lib/groq');
const { limpiar } = require('../lib/auditoria');
const { crearPlanes } = require('../lib/planes');
const { leerConfig } = require('../lib/config');

const cliente = (respuesta) => ({ chat: { completions: { create: async () => (typeof respuesta === 'function' ? respuesta() : { choices: [{ message: { content: respuesta } }] }) } } });
const valido = JSON.stringify({ roles: [{ nombre: 'Staff' }], categorias: [{ nombre: 'General', canales: [{ nombre: 'chat', tipo: 'texto' }] }] });
const args = (c) => ({ cliente: c, modelo: 'm', protegidos: [] });

test('usa el plan de Groq solo si cumple el esquema', async () => {
    assert.equal((await pedirPlan('un servidor de comunidad', args(cliente(valido)))).ok, true);
    for (const mala of ['no es json', '{"roles":[],"categorias":[],"x":1}', JSON.stringify({ roles: [{ nombre: 'A', permisos: ['Administrator'] }], categorias: [] })]) {
        const r = await pedirPlan('un servidor de comunidad', args(cliente(mala)));
        assert.equal(r.ok, false);
        assert.ok(!r.plan);
    }
});

test('rechaza pedidos vacíos o demasiado largos sin llamar a Groq', async () => {
    const c = cliente(() => { throw new Error('no debía llamarse'); });
    assert.equal((await pedirPlan('hi', args(c))).ok, false);
    assert.equal((await pedirPlan('x'.repeat(601), args(c))).ok, false);
});

test('un error de Groq no filtra claves ni el mensaje original', async () => {
    const c = cliente(() => { const e = new Error('Bearer gsk_SECRETOSECRETOSECRETO falló'); e.status = 401; throw e; });
    const r = await pedirPlan('un servidor de comunidad', args(c));
    assert.equal(r.ok, false);
    assert.ok(!JSON.stringify(r).includes('gsk_'));
    assert.equal(errorSeguro(new Error('gsk_abc')), 'No se pudo consultar a Groq.');
});

test('la auditoría tapa tokens y claves', () => {
    const t = `a Bot ${'A'.repeat(30)} b gsk_${'x'.repeat(20)} c ${'M'.repeat(24)}.${'n'.repeat(6)}.${'o'.repeat(27)}`;
    const l = limpiar(t);
    assert.ok(!l.includes('gsk_x') && !l.includes('MMMMMM') && !l.includes('AAAAAA'));
});

test('los planes los aplica solo quien los pidió y vencen', () => {
    let t = 0; const p = crearPlanes({ ttlMs: 1000, ahora: () => t });
    const id = p.guardar('u1', { x: 1 });
    assert.equal(p.obtener(id, 'u1').ok, true);
    assert.equal(p.obtener(id, 'u2').motivo, 'ajeno');
    t = 1001; assert.equal(p.obtener(id, 'u1').motivo, 'inexistente');
});

test('DRY_RUN es true por defecto y solo se apaga con "false" exacto', () => {
    assert.equal(leerConfig({}).dryRun, true);
    for (const v of ['', 'true', 'TRUE', '0', 'no', 'falso', 'f']) assert.equal(leerConfig({ DRY_RUN: v }).dryRun, true, v);
    assert.equal(leerConfig({ DRY_RUN: 'false' }).dryRun, false);
    assert.deepEqual(leerConfig({}).falta.includes('GROQ_API_KEY'), true);
});
