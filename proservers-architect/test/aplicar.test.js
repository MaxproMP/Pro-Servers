'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { construirCambios, resumir } = require('../lib/aplicar');

const snap = () => ({
    roles: [{ id: '100000000000000001', name: 'Miembro', managed: false }, { id: '100000000000000002', name: 'Bot', managed: true }, { id: '100000000000000003', name: 'Viejo', managed: false }],
    categorias: [{ id: '200000000000000001', name: 'General', hijos: 1 }, { id: '200000000000000002', name: 'Obsoleta', hijos: 1 }],
    canales: [
        { id: '300000000000000001', name: 'chat', parentId: '200000000000000001' },
        { id: '300000000000000002', name: 'viejo', parentId: '200000000000000002' },
        { id: '300000000000000003', name: 'sin-tocar', parentId: '200000000000000001' },
    ],
});
const tipos = (r) => r.acciones.map((a) => `${a.tipo}:${a.nombre}`);

test('lo que existe en el servidor y no está en el plan jamás se borra', () => {
    const plan = { roles: [{ nombre: 'Staff' }], categorias: [{ nombre: 'Nueva', canales: [{ nombre: 'hola', tipo: 'texto' }] }] };
    const r = construirCambios(plan, snap());
    assert.deepEqual(tipos(r), ['crear_rol:Staff', 'crear_categoria:Nueva', 'crear_canal:hola']);
    assert.equal(r.acciones.some((a) => a.tipo.startsWith('borrar')), false);
});

test('lo que ya existe se omite (no se modifica ni duplica)', () => {
    const plan = { roles: [{ nombre: 'miembro' }], categorias: [{ nombre: 'General', canales: [{ nombre: 'chat', tipo: 'texto' }, { nombre: 'nuevo', tipo: 'texto' }] }] };
    const r = construirCambios(plan, snap());
    assert.deepEqual(tipos(r), ['crear_canal:nuevo']);
    assert.equal(r.omitidos.length, 3); // rol, categoría y canal ya existentes
});

test('solo se borra con borrar:true, id real y nombre idéntico', () => {
    const plan = {
        roles: [{ nombre: 'Viejo', id: '100000000000000003', borrar: true }],
        categorias: [{ nombre: 'Obsoleta', id: '200000000000000002', borrar: true, canales: [{ nombre: 'viejo', tipo: 'texto', id: '300000000000000002', borrar: true }] }],
    };
    const r = construirCambios(plan, snap());
    assert.deepEqual(tipos(r).sort(), ['borrar_canal:viejo', 'borrar_categoria:Obsoleta', 'borrar_rol:Viejo']);
});

test('no borra con nombre distinto, id inexistente, roles del sistema ni categorías con canales sin marcar', () => {
    const plan = {
        roles: [
            { nombre: 'Otro', id: '100000000000000003', borrar: true },
            { nombre: 'Bot', id: '100000000000000002', borrar: true },
            { nombre: 'Fantasma', id: '100000000000000099', borrar: true },
        ],
        categorias: [{ nombre: 'General', id: '200000000000000001', borrar: true, canales: [] }],
    };
    const r = construirCambios(plan, snap());
    assert.equal(r.acciones.length, 0);
    assert.equal(r.omitidos.length, 4);
});

test('los ids protegidos no se tocan nunca, aunque el plan los marque (defensa en profundidad)', () => {
    const plan = {
        roles: [{ nombre: 'Viejo', id: '100000000000000003', borrar: true }],
        categorias: [{ nombre: 'General', canales: [{ nombre: 'sin-tocar', tipo: 'texto', id: '300000000000000003', borrar: true }] }],
    };
    const r = construirCambios(plan, snap(), new Set(['100000000000000003', '200000000000000001']));
    assert.equal(r.acciones.some((a) => a.tipo.startsWith('borrar')), false);
    assert.equal(r.omitidos.filter((o) => o.includes('protegid')).length, 2);
});

test('el resumen entra en un mensaje de Discord', () => {
    const plan = { roles: Array.from({ length: 50 }, (_, i) => ({ nombre: `rol-${i}` })), categorias: [] };
    assert.ok(resumir(construirCambios(plan, snap()), 1800).length <= 1800);
});
