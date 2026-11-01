'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { planear, ESTRUCTURA, P } = require('../scripts/reconstruir');

const EVERYONE = '900000000000000000', STAFF = ['900000000000000001'];
const actual = [
    { id: '100000000000000001', name: 'STATS', type: 4 },
    { id: '100000000000000002', name: 'Miembros: 1', type: 2, parent_id: '100000000000000001' },
    { id: '100000000000000003', name: 'viejo', type: 0 },
    { id: '100000000000000004', name: 'Vieja cat', type: 4 },
];
const prot = ['100000000000000001', '100000000000000002'];
const plan = planear(actual, { protegidos: prot, everyoneId: EVERYONE, staffIds: STAFF });
const permisoEveryone = (p) => p.find((o) => o.id === EVERYONE);
const find = (cat, nombre) => plan.crear.find((c) => c.nombre === cat).canales.find((c) => c.nombre === nombre);

test('lo protegido nunca se borra y lo demás sí', () => {
    assert.deepEqual(plan.borrar.map((c) => c.id).sort(), ['100000000000000003', '100000000000000004']);
    assert.deepEqual(plan.conservar.map((c) => c.id).sort(), prot);
});

test('la estructura tiene las 7 categorías y los canales pedidos', () => {
    assert.deepEqual(ESTRUCTURA.map((c) => c.nombre), ['INFO', 'COMUNIDAD', 'SERVICIOS', 'SOPORTE', 'ALIANZAS', 'STAFF', 'AUDITORÍA']);
    assert.equal(ESTRUCTURA.reduce((n, c) => n + c.canales.length, 0), 6 + 7 + 8 + 4 + 4 + 5 + 6);
});

test('categorías públicas: @everyone ve pero no escribe, salvo los canales de excepción', () => {
    for (const cat of plan.crear.filter((c) => c.acceso === 'publico')) {
        const o = permisoEveryone(cat.permisos);
        assert.ok(BigInt(o.allow) & P.VER);
        assert.ok(BigInt(o.deny) & P.ENVIAR);
    }
    for (const [cat, canal] of [['COMUNIDAD', 'general'], ['COMUNIDAD', 'chat-es'], ['SOPORTE', 'chat-cliente'], ['COMUNIDAD', 'sorteos'], ['COMUNIDAD', 'invitaciones'], ['SERVICIOS', 'comandos'], ['SOPORTE', 'tickets']]) {
        assert.ok(BigInt(permisoEveryone(find(cat, canal).permisos).allow) & P.ENVIAR, `${canal} debe poder escribirse`);
    }
    for (const [cat, canal] of [['INFO', 'bienvenida'], ['INFO', 'reglas'], ['INFO', 'anuncios'], ['COMUNIDAD', 'rw-invites'], ['ALIANZAS', 'alianzas']]) {
        assert.ok(BigInt(permisoEveryone(find(cat, canal).permisos).deny) & P.ENVIAR, `${canal} debe ser solo lectura`);
    }
});

test('STAFF y AUDITORÍA: @everyone no ve nada y solo ADMIN_ROLE_IDS accede (categoría y canales)', () => {
    for (const nombre of ['STAFF', 'AUDITORÍA']) {
        const cat = plan.crear.find((c) => c.nombre === nombre);
        for (const permisos of [cat.permisos, ...cat.canales.map((c) => c.permisos)]) {
            assert.ok(BigInt(permisoEveryone(permisos).deny) & P.VER);
            assert.ok(permisos.filter((o) => o.id !== EVERYONE).every((o) => STAFF.includes(o.id) && BigInt(o.allow) & P.VER));
            assert.equal(permisos.length, 1 + STAFF.length);
        }
    }
});

test('el script no usa ningún endpoint de borrado ni de edición de roles', () => {
    const src = fs.readFileSync(path.join(__dirname, '..', 'scripts', 'reconstruir.js'), 'utf8');
    assert.ok(!/api\('(POST|PATCH|DELETE|PUT)',\s*`\/guilds\/\$\{guildId\}\/roles/.test(src));
    assert.ok(!/\/members\//.test(src));
});
