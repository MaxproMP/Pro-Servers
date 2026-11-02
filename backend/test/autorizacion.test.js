'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const os = require('os');
const path = require('path');
const archivos = require('../lib/archivos');
const permisos = require('../lib/permisos');
const { puedeOperar } = require('../lib/acceso');
const { crearAutorizacion } = require('../lib/autorizacion');

const BASE = fs.mkdtempSync(path.join(os.tmpdir(), 'ps-aut-'));
for (const d of ['world', 'world_nether', 'plugins', 'mods', 'backups', 'libraries', 'config']) fs.mkdirSync(path.join(BASE, d));
fs.writeFileSync(path.join(BASE, 'server.properties'), 'x');
fs.writeFileSync(path.join(BASE, 'server.jar'), 'x');
fs.writeFileSync(path.join(BASE, 'world', 'level.dat'), 'x');
fs.symlinkSync(path.join(BASE, 'world'), path.join(BASE, 'config', 'atajo')); // un enlace "inocente" que apunta al mundo
test.after(() => fs.rmSync(BASE, { recursive: true, force: true }));

const SERVIDORES = { 'srv-1': { uid: 'dueno', srv: { id: 'srv-1', members: [{ uid: 'heredado' }] } } }; // "members" del archivo viejo: ya no cuenta
const aut = crearAutorizacion({
    ubicarServidor: (id) => SERVIDORES[id] || null,
    puedeOperar, archivos, permisos,
    baseArchivos: () => BASE,
});

const resFalso = () => { const r = { codigo: null, cuerpo: null, status(c) { r.codigo = c; return r; }, json(b) { r.cuerpo = b; return r; } }; return r; };
/** Corre un middleware y dice cómo terminó: 'siguió' o el código HTTP con que cortó. */
function correr(mw, req) {
    const res = resFalso(); let siguio = false;
    mw(req, res, () => { siguio = true; });
    return siguio ? 'siguió' : res.codigo;
}
const cabecera = (permisosDe, id = 'srv-1') => new Map([[id, { permisos: permisosDe, owner: 'maxpro' }]]);
/** Una petición ya autenticada por Laravel: uid, rol y accesos. */
const peticion = (uid, { rol = 'usuario', accesos = new Map(), metodo = 'POST', url = '/api/server/start', body = {}, query = {} } = {}) =>
    ({ uid, rol, accesos, method: metodo, originalUrl: url, body: { serverId: 'srv-1', ...body }, query });
/** Pasa por exigirPropiedad y devuelve la petición enriquecida (o el código con que cortó). */
function autenticada(req) {
    const res = resFalso(); let ok = false;
    aut.exigirPropiedad(req, res, () => { ok = true; });
    return ok ? req : res.codigo;
}

test('exigirPropiedad: el dueño y ceo/admin entran; un extraño, no; el archivo viejo de invitados ya no cuenta', () => {
    assert.equal(autenticada(peticion('dueno')).servidor.miembro, false);
    assert.equal(autenticada(peticion('otro', { rol: 'ceo' })).servidor.miembro, false);
    assert.equal(autenticada(peticion('otro', { rol: 'admin' })).servidor.miembro, false);
    assert.equal(autenticada(peticion('extrano')), 403);
    assert.equal(autenticada(peticion('soporte', { rol: 'soporte' })), 403);
    assert.equal(autenticada(peticion('heredado')), 403);                                   // figura en srv.members pero no en SQL Server
    assert.equal(autenticada(peticion('extrano', { accesos: cabecera(['iniciar'], 'srv-2') })), 403);   // tiene acceso a OTRO servidor
    assert.equal(autenticada(peticion('dueno', { body: { serverId: 'srv-x' } })), 404);
    assert.equal(autenticada(peticion('dueno', { body: { serverId: '' } })), 400);
});

test('exigirPropiedad: el invitado entra con sus permisos y el nombre del dueño', () => {
    const r = autenticada(peticion('inv', { accesos: cabecera(['iniciar', 'consola']) }));
    assert.deepEqual([r.servidor.miembro, r.servidor.permisos, r.servidor.owner], [true, ['iniciar', 'consola'], 'maxpro']);
});

// Una acción por permiso: [permiso, método, url, body, query]
const ACCIONES = [
    ['iniciar', 'POST', '/api/server/start'], ['detener', 'POST', '/api/server/stop'], ['detener', 'POST', '/api/server/restart'],
    ['consola', 'POST', '/api/server/command'], ['registro', 'POST', '/api/server/mine-ai'], ['jugadores', 'GET', '/api/server/players'],
    ['opciones', 'GET', '/api/server/settings'], ['opciones', 'POST', '/api/server/settings'],
    ['tunel', 'GET', '/api/server/network'], ['tunel', 'POST', '/api/server/network/reset'], ['tunel', 'GET', '/api/server/playitlogs'], ['tunel', 'POST', '/api/project/ip'],
];

test('cada permiso concedido deja pasar su acción y cada uno no concedido responde 403', () => {
    for (const [permiso, metodo, url] of ACCIONES) {
        const solo = autenticada(peticion('inv', { metodo, url, accesos: cabecera([permiso]) }));
        assert.equal(correr(aut.exigirPermiso, solo), 'siguió', `${permiso} concedido: ${metodo} ${url}`);
        const todoMenos = autenticada(peticion('inv', { metodo, url, accesos: cabecera(permisos.DELEGABLES.filter(p => p !== permiso)) }));
        assert.equal(correr(aut.exigirPermiso, todoMenos), 403, `${permiso} NO concedido: ${metodo} ${url}`);
    }
});

test('sin permisos solo se ve el estado; ceo/admin y el dueño no pasan por la matriz', () => {
    const vacio = (metodo, url) => autenticada(peticion('inv', { metodo, url, accesos: cabecera([]) }));
    for (const url of ['/api/server/status', '/api/server/stats', '/api/project/deploy-status']) assert.equal(correr(aut.exigirPermiso, vacio('GET', url)), 'siguió', url);
    for (const [, metodo, url] of ACCIONES) assert.equal(correr(aut.exigirPermiso, vacio(metodo, url)), 403, url);
    assert.equal(correr(aut.exigirPermiso, autenticada(peticion('dueno', { url: '/api/project/delete' }))), 'siguió');
    assert.equal(correr(aut.exigirPermiso, autenticada(peticion('x', { rol: 'admin', url: '/api/server/ruta-inventada' }))), 'siguió');
});

test('lo que no está en la matriz (borrar, duplicar, rutas nuevas, otros métodos) se rechaza al invitado aunque tenga todos los permisos', () => {
    const todos = permisos.DELEGABLES;
    for (const [metodo, url] of [['POST', '/api/project/delete'], ['POST', '/api/project/clone'], ['POST', '/api/server/loquesea'], ['GET', '/api/server/start'], ['DELETE', '/api/server/stop'], ['POST', '/api/server/members/add'], ['POST', '/API/SERVER/Reinstalar/']]) {
        assert.equal(correr(aut.exigirPermiso, autenticada(peticion('inv', { metodo, url, accesos: cabecera(todos) }))), 403, `${metodo} ${url}`);
    }
    // Mayúsculas y barras no engañan a la matriz: /API/Server//START/ sigue pidiendo "iniciar".
    assert.equal(correr(aut.exigirPermiso, autenticada(peticion('inv', { url: '/API/Server//START/?serverId=srv-1', accesos: cabecera(['consola']) }))), 403);
    assert.equal(correr(aut.exigirPermiso, autenticada(peticion('inv', { url: '/API/Server//START/?serverId=srv-1', accesos: cabecera(['iniciar']) }))), 'siguió');
});

test('soloDueno corta a los invitados y deja pasar al dueño y a ceo/admin', () => {
    assert.equal(correr(aut.soloDueno, autenticada(peticion('inv', { accesos: cabecera(permisos.DELEGABLES) }))), 403);
    assert.equal(correr(aut.soloDueno, autenticada(peticion('dueno'))), 'siguió');
    assert.equal(correr(aut.soloDueno, autenticada(peticion('x', { rol: 'ceo' }))), 'siguió');
});

test('cambiar la versión exige además "software"; sin cambiar la versión no', () => {
    const inv = (p) => autenticada(peticion('inv', { accesos: cabecera(p) }));
    assert.equal(aut.negarCambioDeSoftware(inv(['opciones']), { VERSION: '1.20.1' }, '1.21.4'), true);
    assert.equal(aut.negarCambioDeSoftware(inv(['opciones', 'software']), { VERSION: '1.20.1' }, '1.21.4'), false);
    assert.equal(aut.negarCambioDeSoftware(inv(['opciones']), { VERSION: '1.21.4' }, '1.21.4'), false);
    assert.equal(aut.negarCambioDeSoftware(autenticada(peticion('dueno')), { VERSION: '1.20.1' }, '1.21.4'), false);
});

/* ---------- Gestor de archivos ---------- */
const archivo = (p, accesos = [p], opciones) => (rel, op) => {
    const req = autenticada(peticion('inv', { accesos: cabecera(accesos) }));
    try { aut.permitirArchivo(req, rel, op); return 'ok'; } catch (e) { return e.status ?? `error ${e.message}`; }
};

test('archivos: cada categoría pide su permiso y solo ese', () => {
    const casos = [
        ['archivos', 'server.properties', 'config'], ['mundos', 'world', 'world/level.dat', 'world_nether'], ['plugins', 'plugins', 'mods'],
        ['respaldos', 'backups'], ['software', 'server.jar', 'libraries'],
    ];
    for (const [perm, ...rutas] of casos) {
        for (const ruta of rutas) {
            assert.equal(archivo(perm)(ruta), 'ok', `${perm} → ${ruta}`);
            const otros = permisos.PERMISOS_ARCHIVOS.filter(p => p !== perm);
            assert.equal(archivo(null, otros)(ruta), 403, `todo menos ${perm} → ${ruta}`);
        }
    }
    assert.equal(archivo(null, ['iniciar', 'consola', 'opciones', 'tunel'])('server.properties'), 403);   // sin ningún permiso de archivos
    assert.equal(archivo(null, ['respaldos'])(''), 'ok');                                                    // la raíz: cualquiera de los cinco
    assert.equal(archivo(null, ['iniciar'])(''), 403);
});

test('archivos: un enlace simbólico no salta el permiso de mundos', () => {
    assert.equal(archivo('archivos')('config/atajo/level.dat'), 403);       // parece "archivos" pero es el mundo
    assert.equal(archivo('mundos')('config/atajo/level.dat'), 403);         // y la ruta pedida es "archivos": hacen falta las dos
    assert.equal(archivo(null, ['archivos', 'mundos'])('config/atajo/level.dat'), 'ok');
});

test('archivos: mover o subir exige el permiso de las dos puntas y rutas inválidas ni se clasifican', () => {
    const inv = autenticada(peticion('inv', { accesos: cabecera(['archivos']) }));
    const mover = (a, b) => { try { aut.permitirArchivo(inv, a); aut.permitirArchivo(inv, b, { crear: true }); return 'ok'; } catch (e) { return e.status; } };
    assert.equal(mover('server.properties', 'copia.properties'), 'ok');
    assert.equal(mover('server.properties', 'world/x'), 403);
    assert.equal(mover('world/level.dat', 'x'), 403);
    assert.equal(mover('server.properties', 'plugins/x.jar'), 403);
    assert.equal(archivo('plugins')(path.posix.join('plugins', 'a.jar'), ['plugins'], { crear: true }), 'ok');                // subida a plugins
    assert.equal(archivo(null, ['archivos'])(path.posix.join('plugins', 'a.jar'), { crear: true }), 403);
    assert.equal(archivo('archivos')('../fuera'), 400);                                                                    // la jaula la rechaza antes
    assert.equal(archivo('archivos')('a/../../fuera'), 400);
});

test('archivos: el dueño y ceo/admin no pasan por la clasificación', () => {
    for (const req of [autenticada(peticion('dueno')), autenticada(peticion('x', { rol: 'admin' }))]) {
        assert.doesNotThrow(() => aut.permitirArchivo(req, 'world/level.dat'));
        assert.doesNotThrow(() => aut.permitirArchivo(req, 'config/atajo/level.dat'));
    }
});
