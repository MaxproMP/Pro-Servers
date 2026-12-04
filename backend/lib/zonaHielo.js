'use strict';
/**
 * Zona de Hielo: retención y descarga de los archivos de un servidor suspendido.
 *
 * - El día de congelado queda en el registro (frozenAt). Los días se cuentan por fecha de Buenos Aires (UTC-3, sin horario
 *   de verano): congelado el 3/12 a cualquier hora, con 10 días de retención, los archivos se eliminan el 13/12 y se pueden
 *   descargar hasta el 12/12 inclusive. Laravel usa la misma cuenta (App\Services\ZonaHielo).
 * - Los días de retención los define Laravel (ZONA_HIELO_DIAS_RETENCION) y llegan firmados en la cabecera x-retencion-dias.
 * - La descarga es un ZIP en streaming de servers/<id>, sin los archivos internos con claves (.rcon-cli.*, *.env) y con la
 *   contraseña RCON de server.properties en blanco.
 */
const fs = require('fs');
const path = require('path');
const { ZipArchive } = require('archiver'); // archiver v8: clases en vez de la función archiver('zip')

const DIA_MS = 24 * 60 * 60 * 1000;
const OFFSET_BA_MS = -3 * 60 * 60 * 1000; // America/Argentina/Buenos_Aires
const DIAS_DEFECTO = 10;

/** Días de retención: entero entre 1 y 365; cualquier otra cosa usa el valor por defecto (10). */
function diasRetencion(valor) {
    const n = Number.parseInt(String(valor ?? ''), 10);
    return Number.isInteger(n) && n >= 1 && n <= 365 ? n : DIAS_DEFECTO;
}

/** Número de día de Buenos Aires (días desde 1970) de un instante. */
const diaBA = (fecha) => Math.floor((new Date(fecha).getTime() + OFFSET_BA_MS) / DIA_MS);

/** Comienzo (00:00 de Buenos Aires) de la fecha de eliminación, como Date. null si no hay fecha de congelado válida. */
function fechaEliminacion(frozenAt, dias) {
    if (!frozenAt || Number.isNaN(new Date(frozenAt).getTime())) return null;
    return new Date((diaBA(frozenAt) + dias) * DIA_MS - OFFSET_BA_MS);
}

/** "AAAA-MM-DD" (fecha de Buenos Aires) del último día en que se puede descargar. */
function ultimoDiaDescarga(frozenAt, dias) {
    const fin = fechaEliminacion(frozenAt, dias);
    return fin ? new Date(fin.getTime() + OFFSET_BA_MS - DIA_MS).toISOString().slice(0, 10) : null;
}

const vencido = (srv, dias, ahora = Date.now()) => {
    const fin = fechaEliminacion(srv.frozenAt, dias);
    return fin !== null && ahora >= fin.getTime();
};

/** Datos de la Zona de Hielo que ve el panel en la lista de servidores. */
function infoHielo(srv, dias) {
    if (srv.status === 'eliminado') return { eliminado: true };
    if (!srv.frozen || !srv.frozenAt) return null;
    return { desde: srv.frozenAt, eliminaEl: fechaEliminacion(srv.frozenAt, dias).toISOString(), disponibleHasta: ultimoDiaDescarga(srv.frozenAt, dias) };
}

/**
 * ¿Se puede descargar? Devuelve null si sí, o { status, error } si no.
 * Solo el dueño (ni invitados ni staff), solo con el servidor congelado o detenido, y antes de la fecha de eliminación.
 */
function motivoSinDescarga({ hit, uid, encendido, dias, ahora = Date.now() }) {
    if (!hit) return { status: 404, error: 'Servidor no encontrado.' };
    if (!uid || hit.uid !== uid) return { status: 403, error: 'Solo el dueño de la cuenta puede descargar los archivos del servidor.' };
    const srv = hit.srv;
    if (srv.status === 'eliminado' || (srv.frozen && vencido(srv, dias, ahora))) {
        return { status: 410, error: 'El plazo para descargar terminó y los archivos de este servidor se eliminaron.' };
    }
    if (!srv.frozen && encendido) return { status: 409, error: 'Detené el servidor para descargar sus archivos.' };
    return null;
}

// Archivos internos que pueden tener claves del servicio: nunca salen en el ZIP.
const EXCLUIR = (rel) => /(^|\/)\.rcon-cli\.[^/]*$/.test(rel) || /(^|\/)[^/]*\.env$/.test(rel) || /(^|\/)\.env(\.[^/]*)?$/.test(rel);

/**
 * Escribe en `destino` (la respuesta HTTP) un ZIP de todo `base`, en streaming. No sigue enlaces simbólicos fuera de la
 * carpeta: los enlaces se omiten. Devuelve una promesa que termina cuando el ZIP se cerró.
 */
function zipServidor(base, destino, { nivel = 6 } = {}) {
    const zip = new ZipArchive({ zlib: { level: nivel } });
    const fin = new Promise((resolve, reject) => {
        zip.on('error', reject);
        destino.on('close', resolve);
        destino.on('finish', resolve);
    });
    zip.on('warning', (e) => { if (e.code !== 'ENOENT') zip.emit('error', e); });
    zip.pipe(destino);

    const recorrer = (rel) => {
        const abs = path.join(base, rel);
        for (const ent of fs.readdirSync(abs, { withFileTypes: true })) {
            const r = rel ? `${rel}/${ent.name}` : ent.name;
            if (ent.isSymbolicLink() || EXCLUIR(r)) continue;
            if (ent.isDirectory()) { zip.append(null, { name: r + '/' }); recorrer(r); continue; }
            if (!ent.isFile()) continue;
            if (r === 'server.properties') {
                const texto = fs.readFileSync(path.join(base, r), 'utf8').replace(/^(rcon\.password=).*$/m, '$1');
                zip.append(texto, { name: r });
            } else {
                zip.file(path.join(base, r), { name: r });
            }
        }
    };
    if (fs.existsSync(base)) recorrer('');
    zip.finalize();
    return fin;
}

/** Borra el contenido de la carpeta de datos del servidor (la carpeta queda vacía). Devuelve cuántas entradas había. */
function eliminarArchivos(base) {
    if (!fs.existsSync(base)) return 0;
    const entradas = fs.readdirSync(base);
    for (const e of entradas) fs.rmSync(path.join(base, e), { recursive: true, force: true });
    return entradas.length;
}

/**
 * Handler de GET /api/server/descarga?serverId=… (después de exigirPropiedad). deps: ubicarServidor, encendido(serverId)
 * (promesa de boolean), baseArchivos(serverId), auditar(req, evento, datos).
 */
function crearDescarga({ ubicarServidor, encendido, baseArchivos, auditar = () => {} }) {
    return async (req, res) => {
        const serverId = String(req.query?.serverId ?? '');
        const hit = ubicarServidor(serverId);
        const dias = diasRetencion(req.headers['x-retencion-dias']);
        let prendido = false;
        if (hit && hit.uid === req.uid && !hit.srv.frozen) prendido = await encendido(serverId);
        const no = motivoSinDescarga({ hit, uid: req.uid, encendido: prendido, dias });
        if (no) return res.status(no.status).json({ success: false, error: no.error, codigo: no.status === 410 ? 'plazo_vencido' : undefined });

        const nombre = `${String(hit.srv.name || serverId).replace(/[^\w.-]+/g, '_').slice(0, 60) || 'servidor'}-archivos.zip`;
        res.setHeader('Content-Type', 'application/zip');
        res.setHeader('Content-Disposition', `attachment; filename*=UTF-8''${encodeURIComponent(nombre)}`);
        res.setHeader('Cache-Control', 'no-store');
        auditar(req, 'files.zona_hielo.descarga', { congelado: Boolean(hit.srv.frozen) });
        try {
            await zipServidor(baseArchivos(serverId), res);
        } catch (e) {
            if (!res.headersSent) return res.status(500).json({ success: false, error: 'No se pudo armar el ZIP.' });
            res.destroy(e);
        }
    };
}

module.exports = { DIAS_DEFECTO, diasRetencion, fechaEliminacion, ultimoDiaDescarga, vencido, infoHielo, motivoSinDescarga, zipServidor, eliminarArchivos, crearDescarga, EXCLUIR };
