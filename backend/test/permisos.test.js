'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../lib/permisos');
const A = require('../lib/archivos');
const fs = require('fs');
const os = require('os');
const path = require('path');

test('la matriz: 15 permisos en 3 grupos, 12 delegables y 3 solo del dueño', () => {
    assert.deepEqual(P.GRUPOS, {
        Control: ['iniciar', 'detener', 'consola', 'registro', 'jugadores'],
        Opciones: ['opciones', 'tunel', 'reinstalar', 'duplicar', 'compartir'],
        Archivos: ['archivos', 'mundos', 'plugins', 'respaldos', 'software'],
    });
    const todos = Object.values(P.GRUPOS).flat();
    assert.equal(todos.length, 15);
    assert.equal(P.DELEGABLES.length, 12);
    assert.deepEqual([...P.DELEGABLES, ...P.SOLO_DUENO].sort(), [...todos].sort());
});

test('cada ruta del demonio exige el permiso de la matriz y lo que no figura se rechaza', () => {
    const esperado = {
        'POST /api/server/start': ['iniciar'], 'POST /api/server/stop': ['detener'], 'POST /api/server/restart': ['detener'],
        'POST /api/server/command': ['consola'], 'POST /api/server/mine-ai': ['registro'], 'GET /api/server/players': ['jugadores'],
        'GET /api/server/settings': ['opciones'], 'POST /api/server/settings': ['opciones'],
        'GET /api/server/network': ['tunel'], 'POST /api/server/network/reset': ['tunel'], 'GET /api/server/playitlogs': ['tunel'], 'POST /api/project/ip': ['tunel'],
        'GET /api/server/status': [], 'GET /api/server/stats': [], 'GET /api/project/deploy-status': [],
    };
    for (const [clave, req] of Object.entries(esperado)) {
        const [m, r] = clave.split(' ');
        assert.deepEqual(P.requeridos(m, r), req, clave);
    }
    for (const [m, r] of [['GET', '/api/server/start'], ['POST', '/api/project/delete'], ['POST', '/api/project/clone'], ['POST', '/api/server/loquesea'], ['POST', '/api/server/members/add'], ['DELETE', '/api/server/start']]) {
        assert.equal(P.requeridos(m, r), null, `${m} ${r}`);
    }
});

test('la ruta se normaliza como lo hace Express: mayúsculas, barras repetidas y finales, query', () => {
    assert.equal(P.normalizarRuta('/API/Server//START/?serverId=x'), 'api/server/start');
    assert.deepEqual(P.requeridos('post', '/API/server/START/'), ['iniciar']);
});

test('ningún permiso del dueño aparece en la tabla de rutas', () => {
    for (const v of Object.values(P.RUTAS)) assert.ok(v === '' || P.DELEGABLES.includes(v), v);
});

test('clasifica el gestor de archivos por categoría (mismos casos que Laravel)', () => {
    const casos = {
        '': ['*archivos'], '/': ['*archivos'], '.': ['*archivos'],
        world: ['mundos'], 'world/region/r.0.0.mca': ['mundos'], 'World/level.dat': ['mundos'], world_nether: ['mundos'], 'world_the_end/x': ['mundos'],
        'worlds/Mundo/db': ['mundos'], 'world-1': ['mundos'], 'worldbackup/x': ['archivos'], 'worldedit.yml': ['archivos'],
        plugins: ['plugins'], 'plugins/WorldEdit.jar': ['plugins'], 'mods/a.jar': ['plugins'], 'PLUGINS/x': ['plugins'],
        'backups/2026.zip': ['respaldos'], respaldos: ['respaldos'],
        'server.jar': ['software'], 'paper-1.21.jar': ['software'], 'libraries/x': ['software'], versions: ['software'], 'cache/x': ['software'],
        'start.sh': ['software'], 'run.bat': ['software'], bedrock_server: ['software'],
        'config/lib.jar': ['archivos'], 'server.properties': ['archivos'], 'ops.json': ['archivos'], 'config/x.yml': ['archivos'],
        'plugins\\x': ['plugins'], './world/./x': ['mundos'],
    };
    for (const [ruta, esperado] of Object.entries(casos)) assert.deepEqual(P.permisosDeArchivo(ruta), esperado, JSON.stringify(ruta));
});

test('alcanza(): todos los pedidos; la raíz se cumple con cualquiera de los cinco de archivos', () => {
    assert.equal(P.alcanza([], []), true);
    assert.equal(P.alcanza(['iniciar'], ['iniciar', 'consola']), true);
    assert.equal(P.alcanza(['iniciar', 'consola'], ['iniciar']), false);
    assert.equal(P.alcanza(['*archivos'], ['software']), true);
    assert.equal(P.alcanza(['*archivos'], ['iniciar', 'consola', 'opciones']), false);
    assert.equal(P.alcanza(['archivos', 'plugins'], ['archivos']), false);
    assert.equal(P.alcanza(['iniciar'], undefined), false);
});

test('cambiar la versión exige "software" solo si de verdad cambia', () => {
    assert.equal(P.cambiaSoftware({ VERSION: '1.21.4' }, '1.21.4'), false);
    assert.equal(P.cambiaSoftware({ VERSION: 'LATEST' }, undefined), false);
    assert.equal(P.cambiaSoftware({ VERSION: '1.20.1' }, '1.21.4'), true);
    assert.equal(P.cambiaSoftware({ VERSION: 'LATEST' }, '1.21.4'), true);
    assert.equal(P.cambiaSoftware({ MOTD: 'x' }, '1.21.4'), false);   // modpack: no hay VERSION en los cambios
});

const cabecera = (obj) => Buffer.from(JSON.stringify(obj)).toString('base64');

test('la cabecera de accesos se lee con los permisos delegables y falla cerrada', () => {
    const m = P.decodificarAccesos(cabecera({ 'srv-1': { p: ['consola', 'iniciar', 'compartir', 'inventado'], o: 'maxpro' }, 'srv-2': { p: [] } }));
    assert.deepEqual([...m.keys()], ['srv-1', 'srv-2']);
    assert.deepEqual(m.get('srv-1'), { permisos: ['iniciar', 'consola'], owner: 'maxpro' });   // sin "compartir" ni inventados
    assert.deepEqual(m.get('srv-2'), { permisos: [], owner: null });
    for (const malo of [undefined, null, '', 'no-es-base64!!', cabecera([1, 2]), cabecera('x'), cabecera(null), Buffer.from('{rota').toString('base64'), 'a'.repeat(70000)]) {
        assert.equal(P.decodificarAccesos(malo).size, 0, String(malo).slice(0, 20));
    }
    assert.equal(P.decodificarAccesos(cabecera({ '../x': { p: ['iniciar'] }, 'SRV 1': { p: ['iniciar'] }, 'srv-1': { p: 'iniciar' } })).size, 0);
});

test('el gestor de archivos clasifica por la ruta REAL: un enlace simbólico no salta el permiso de mundos', () => {
    const base = fs.mkdtempSync(path.join(os.tmpdir(), 'ps-perm-'));
    try {
        fs.mkdirSync(path.join(base, 'world'));
        fs.writeFileSync(path.join(base, 'world', 'level.dat'), 'x');
        fs.mkdirSync(path.join(base, 'config'));
        fs.symlinkSync(path.join(base, 'world'), path.join(base, 'config', 'atajo'));
        fs.mkdirSync(path.join(base, 'plugins'));
        fs.writeFileSync(path.join(base, 'notas.txt'), 'x');

        assert.equal(A.rutaReal(base, 'notas.txt'), 'notas.txt');
        assert.equal(A.rutaReal(base, 'config/atajo/level.dat'), 'world/level.dat');       // el pedido parece "archivos", la realidad es "mundos"
        assert.deepEqual(P.permisosDeArchivo(A.normalizar('config/atajo/level.dat')), ['archivos']);
        assert.deepEqual(P.permisosDeArchivo(A.rutaReal(base, 'config/atajo/level.dat')), ['mundos']);
        assert.equal(A.rutaReal(base, 'no-existe/x'), null);
        assert.equal(A.rutaReal(base, '../fuera'), null);
        assert.equal(A.rutaReal(base, 'nuevo.txt', { crear: true }), 'nuevo.txt');
    } finally {
        fs.rmSync(base, { recursive: true, force: true });
    }
});
