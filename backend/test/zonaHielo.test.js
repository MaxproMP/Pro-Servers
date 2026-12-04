'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { PassThrough } = require('stream');
const AdmZip = require('adm-zip');
const zh = require('../lib/zonaHielo');
const { aplicarCongelado, cambiosDeCongelado } = require('../lib/despliegue');

const DIA = 24 * 60 * 60 * 1000;

/** Respuesta HTTP falsa: guarda status, cabeceras, JSON y el cuerpo binario. */
function respuesta() {
    const r = new PassThrough();
    const partes = [];
    r.on('data', (c) => partes.push(c));
    Object.assign(r, {
        statusCode: 200, cabeceras: {}, cuerpoJson: null, headersSent: false,
        setHeader(k, v) { this.cabeceras[k.toLowerCase()] = v; },
        status(c) { this.statusCode = c; return this; },
        json(o) { this.cuerpoJson = o; this.end(); return this; },
        buffer: () => Buffer.concat(partes),
    });
    return r;
}

/** Carpeta de servidor de prueba con un mundo, la config y los archivos internos que no tienen que salir. */
function carpetaServidor() {
    const base = fs.mkdtempSync(path.join(os.tmpdir(), 'zh-'));
    fs.mkdirSync(path.join(base, 'world/region'), { recursive: true });
    fs.writeFileSync(path.join(base, 'world/level.dat'), 'nivel');
    fs.writeFileSync(path.join(base, 'world/region/r.0.0.mca'), Buffer.alloc(4096, 7));
    fs.writeFileSync(path.join(base, 'server.properties'), 'motd=Hola\nrcon.password=clave-interna\nserver-port=25565\n');
    fs.writeFileSync(path.join(base, '.rcon-cli.env'), 'password=clave-interna');
    fs.writeFileSync(path.join(base, '.rcon-cli.yaml'), 'password: clave-interna');
    fs.writeFileSync(path.join(base, 'proveedor.env'), 'CF_API_KEY=algo');
    return base;
}

const congelado = (diasAtras, extra = {}) => ({
    uid: 'dueno', srv: { id: 'srv1', name: 'Mi Mundo', frozen: true, frozenAt: new Date(Date.now() - diasAtras * DIA).toISOString(), ...extra },
});

async function pedir({ hit, uid, encendido = false, base = carpetaServidor(), dias = '10' }) {
    const res = respuesta();
    const handler = zh.crearDescarga({ ubicarServidor: () => hit, encendido: async () => encendido, baseArchivos: () => base });
    await handler({ query: { serverId: 'srv1' }, headers: { 'x-retencion-dias': dias }, uid }, res);
    return res;
}

test('descarga: un usuario que no es el dueño recibe 403 (invitado o staff incluidos)', async () => {
    const res = await pedir({ hit: congelado(2), uid: 'otro' });
    assert.equal(res.statusCode, 403);
    assert.match(res.cuerpoJson.error, /Solo el dueño/);
});

test('descarga: en Zona de Hielo el dueño recibe 200 con un ZIP de sus archivos, sin claves internas', async () => {
    const res = await pedir({ hit: congelado(2), uid: 'dueno' });
    assert.equal(res.statusCode, 200);
    assert.equal(res.cabeceras['content-type'], 'application/zip');
    assert.match(res.cabeceras['content-disposition'], /Mi_Mundo-archivos\.zip/);
    const zip = new AdmZip(res.buffer());
    const nombres = zip.getEntries().map(e => e.entryName).sort();
    assert.ok(nombres.includes('world/level.dat') && nombres.includes('world/region/r.0.0.mca') && nombres.includes('server.properties'));
    assert.equal(zip.readAsText('world/level.dat'), 'nivel');
    assert.equal(zip.getEntry('world/region/r.0.0.mca').getData().length, 4096);
    for (const n of ['.rcon-cli.env', '.rcon-cli.yaml', 'proveedor.env']) assert.ok(!nombres.includes(n), `no debía incluir ${n}`);
    const props = zip.readAsText('server.properties');
    assert.ok(props.includes('rcon.password=\n') && !props.includes('clave-interna') && props.includes('motd=Hola'));
});

test('descarga: después del plazo responde 410 con un mensaje claro', async () => {
    const res = await pedir({ hit: congelado(11), uid: 'dueno' });
    assert.equal(res.statusCode, 410);
    assert.equal(res.cuerpoJson.codigo, 'plazo_vencido');
    assert.match(res.cuerpoJson.error, /plazo para descargar terminó/);
    const eliminado = await pedir({ hit: { uid: 'dueno', srv: { id: 'srv1', frozen: true, status: 'eliminado' } }, uid: 'dueno' });
    assert.equal(eliminado.statusCode, 410);
});

test('descarga: detenido (sin Zona de Hielo) se puede; encendido no', async () => {
    const detenido = await pedir({ hit: { uid: 'dueno', srv: { id: 'srv1', frozen: false } }, uid: 'dueno' });
    assert.equal(detenido.statusCode, 200);
    const encendido = await pedir({ hit: { uid: 'dueno', srv: { id: 'srv1', frozen: false } }, uid: 'dueno', encendido: true });
    assert.equal(encendido.statusCode, 409);
});

test('plazo: días de Buenos Aires; congelado el 3/12 con 10 días se elimina el 13/12 y se descarga hasta el 12/12', () => {
    const frozenAt = '2026-12-03T23:30:00-03:00'; // tarde del 3/12 en Buenos Aires (ya 4/12 en UTC)
    assert.equal(zh.fechaEliminacion(frozenAt, 10).toISOString(), '2026-12-13T03:00:00.000Z');
    assert.equal(zh.ultimoDiaDescarga(frozenAt, 10), '2026-12-12');
    const srv = { frozen: true, frozenAt };
    assert.equal(zh.vencido(srv, 10, Date.parse('2026-12-12T23:59:00-03:00')), false);
    assert.equal(zh.vencido(srv, 10, Date.parse('2026-12-13T00:00:00-03:00')), true);
    assert.equal(zh.diasRetencion(undefined), 10);
    assert.equal(zh.diasRetencion('abc'), 10);
    assert.equal(zh.diasRetencion('15'), 15);
});

test('congelar fija el día de congelado una sola vez; descongelar lo borra junto con los avisos', () => {
    const ahora = new Date('2026-12-03T12:00:00Z');
    const s = { id: 'a', frozen: false };
    aplicarCongelado([s], true, null, { ahora });
    assert.equal(s.frozenAt, ahora.toISOString());
    aplicarCongelado([s], true, 'reembolso', { ahora: new Date('2026-12-05T12:00:00Z') });
    assert.equal(s.frozenAt, ahora.toISOString()); // el reembolso no reinicia la cuenta
    s.hieloAvisos = [3];
    aplicarCongelado([s], false, 'reembolso');
    assert.deepEqual(cambiosDeCongelado(s), { set: { frozen: false }, unset: ['frozenMotivo', 'frozenAt', 'hieloAvisos'] });
});

test('eliminar archivos deja la carpeta vacía', () => {
    const base = carpetaServidor();
    assert.ok(zh.eliminarArchivos(base) > 0);
    assert.deepEqual(fs.readdirSync(base), []);
    assert.equal(zh.eliminarArchivos(path.join(base, 'no-existe')), 0);
});
