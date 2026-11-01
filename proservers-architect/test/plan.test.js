'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { validarPlan } = require('../lib/plan');

const ID_A = '111111111111111111';
const ID_PROT = '222222222222222222';
const base = () => ({
    resumen: 'Servidor comunidad',
    roles: [{ nombre: 'Staff', color: '#FF0000', permisos: ['ViewChannel', 'ManageMessages'] }],
    categorias: [{ nombre: 'General', canales: [{ nombre: 'chat', tipo: 'texto' }, { nombre: 'voz-1', tipo: 'voz' }] }],
});
const opts = { protegidos: [ID_PROT] };
const rechaza = (plan, texto) => {
    const r = validarPlan(plan, opts);
    assert.equal(r.ok, false);
    if (texto) assert.ok(r.errores.some((e) => e.includes(texto)), `esperaba "${texto}" en ${JSON.stringify(r.errores)}`);
};

test('acepta un plan válido, como objeto y como texto JSON', () => {
    assert.equal(validarPlan(base(), opts).ok, true);
    assert.equal(validarPlan(JSON.stringify(base()), opts).ok, true);
});

test('rechaza JSON inválido o que no es un objeto', () => {
    for (const x of ['{no es json', '', 'null', '[]', '"texto"', 42, null, undefined]) {
        const r = validarPlan(x, opts);
        assert.equal(r.ok, false, String(x));
    }
});

test('rechaza claves desconocidas y listas faltantes', () => {
    rechaza({ ...base(), extra: 1 }, 'clave no permitida');
    rechaza({ roles: [] }, '"categorias"');
    const p = base(); p.roles[0].admin = true; rechaza(p, 'clave no permitida "admin"');
    const q = base(); q.categorias[0].canales[0].webhook = 'x'; rechaza(q, 'clave no permitida "webhook"');
});

test('rechaza permisos peligrosos, colores inválidos y @everyone', () => {
    const a = base(); a.roles[0].permisos = ['Administrator']; rechaza(a, 'permiso no permitido');
    const b = base(); b.roles[0].permisos = ['ManageRoles']; rechaza(b, 'permiso no permitido');
    const c = base(); c.roles[0].color = 'rojo'; rechaza(c, 'color');
    const d = base(); d.roles[0].nombre = '@everyone'; rechaza(d, '@everyone');
});

test('rechaza tipos de canal desconocidos, nombres vacíos o repetidos', () => {
    const a = base(); a.categorias[0].canales[0].tipo = 'foro'; rechaza(a, '"tipo"');
    const b = base(); b.categorias[0].canales[0].nombre = ''; rechaza(b, '"nombre"');
    const c = base(); c.categorias[0].canales.push({ nombre: 'CHAT', tipo: 'texto' }); rechaza(c, 'repetido');
});

test('borrar solo vale como booleano true y con id: "borrados no marcados" se rechazan', () => {
    for (const valor of ['true', 1, 'si', 'yes', {}, null]) {
        const p = base(); p.roles[0].id = ID_A; p.roles[0].borrar = valor;
        rechaza(p, '"borrar" debe ser true o false');
    }
    const sinId = base(); sinId.roles[0].borrar = true; rechaza(sinId, 'indicar el "id"');
    const ok = base(); ok.roles[0].id = ID_A; ok.roles[0].borrar = true;
    assert.equal(validarPlan(ok, opts).ok, true);
    const falso = base(); falso.roles[0].borrar = false;
    assert.equal(validarPlan(falso, opts).ok, true);
});

test('rechaza cualquier rol, categoría o canal protegido, incluso con borrar:false o sin borrar', () => {
    const r = base(); r.roles[0].id = ID_PROT; rechaza(r, 'protegido');
    const c = base(); c.categorias[0].id = ID_PROT; c.categorias[0].borrar = true; rechaza(c, 'protegido');
    const k = base(); k.categorias[0].canales[0].id = ID_PROT; k.categorias[0].canales[0].borrar = false; rechaza(k, 'protegido');
});

test('rechaza ids con formato inválido y planes vacíos o enormes', () => {
    const a = base(); a.roles[0].id = 'abc'; rechaza(a, '"id" inválido');
    rechaza({ roles: [], categorias: [] }, 'vacío');
    const g = base(); g.roles = Array.from({ length: 51 }, (_, i) => ({ nombre: `r${i}` })); rechaza(g, 'máximo');
    assert.equal(validarPlan('x'.repeat(100_001), opts).ok, false);
});
