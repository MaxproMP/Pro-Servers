'use strict';
/**
 * Registro de servidores de Minecraft en MongoDB (colección "servidores"), con una copia en memoria.
 *
 * - Las lecturas son sincrónicas y salen de la memoria: el resto del demonio (permisos, capacidad, Zona de Hielo) sigue
 *   igual. Node es el único que escribe el registro, así que la memoria no se desincroniza.
 * - Cada escritura va primero a Mongo y recién después cambia la memoria: si Mongo falla, la operación da error y nada
 *   cambia.
 * - Después de cada escritura se guarda una copia en projects.json (mismo formato de antes, sin correos). Si Mongo no
 *   responde al arrancar, el demonio levanta en MODO LECTURA con esa copia: se puede ver y operar lo que existe, pero no se
 *   puede escribir el registro (ni crear servidores) hasta que Mongo vuelva. Se reintenta solo cada 30 s.
 * - Las creaciones y los borrados pasan de a uno por un candado (conCandado), y el índice único (host, port) es la segunda
 *   barrera.
 *
 * Documento: los campos de siempre (id, name, edition, software, version, port, containerName, status, limits, motd,
 * createdAt, containerId, error, frozen, frozenMotivo, host, red) más dueno_uid (uid de Firebase), cliente_id y suscripcion_id. Nunca
 * el correo del cliente: es un dato comercial y vive en Azure SQL.
 */
const fs = require('fs');
const path = require('path');

const INTERNOS = ['_id', 'dueno_uid', 'cliente_id', 'suscripcion_id'];
const PROHIBIDOS = ['email', 'correo']; // datos comerciales: nunca entran al registro

class SoloLectura extends Error {
    constructor() { super('El registro de servidores está en modo lectura (MongoDB no responde). Probá en unos minutos.'); this.status = 503; this.codigo = 'registro_solo_lectura'; }
}

const copia = (o) => JSON.parse(JSON.stringify(o));

/** Vista pública de un documento: sin campos internos (es lo que el demonio usaba antes). */
function vista(doc) {
    const s = { ...doc };
    for (const k of INTERNOS) delete s[k];
    return s;
}

/** Quita los datos comerciales de un servidor (se usa al guardar y en la migración). */
function sinDatosComerciales(srv) {
    const s = { ...srv };
    for (const k of PROHIBIDOS) delete s[k];
    return s;
}

/** projects.json (formato viejo { uid: { servers: [...] } }) → documentos. */
function desdeArchivo(json) {
    const docs = [];
    for (const [uid, d] of Object.entries(json && typeof json === 'object' ? json : {})) {
        for (const srv of Array.isArray(d?.servers) ? d.servers : []) {
            if (srv && typeof srv.id === 'string') docs.push({ ...sinDatosComerciales(srv), dueno_uid: uid, cliente_id: srv.cliente_id ?? null, suscripcion_id: srv.suscripcion_id ?? null });
        }
    }
    return docs;
}

/**
 * deps: { conectar: async () => coleccion | lanza, archivo: ruta de projects.json, log, reintentoMs }
 * La colección necesita: createIndex, find().toArray(), insertOne, updateOne, deleteOne, deleteMany.
 */
function crearRegistro({ conectar, archivo, log = console, reintentoMs = 30000 }) {
    const mapa = new Map(); // id → documento completo
    let coleccion = null;
    let modo = 'iniciando';
    let temporizador = null;
    let cola = Promise.resolve();

    const leerArchivo = () => {
        if (!archivo || !fs.existsSync(archivo)) return {};
        try { return JSON.parse(fs.readFileSync(archivo, 'utf8')); } catch (e) {
            // Copia ilegible: se avisa y se trata como vacía. En modo lectura eso deja el registro sin servidores (no se puede
            // crear nada sin Mongo); con Mongo arriba la copia se reescribe entera desde Mongo.
            log.error(`[REGISTRO] La copia ${path.basename(archivo)} no es un JSON válido: ${e.message}`);
            return {};
        }
    };

    /** Copia de respaldo en disco (formato viejo, sin correos), escrita de forma atómica. */
    function guardarCopia() {
        if (!archivo) return;
        try {
            // Archivo temporal en la misma carpeta + fsync + rename: un corte a mitad de la escritura deja la copia anterior
            // entera, nunca un JSON a medias.
            const tmp = `${archivo}.tmp-${process.pid}`;
            fs.mkdirSync(path.dirname(archivo), { recursive: true });
            const fd = fs.openSync(tmp, 'w');
            try { fs.writeFileSync(fd, JSON.stringify(comoDB(true), null, 2)); fs.fsyncSync(fd); } finally { fs.closeSync(fd); }
            fs.renameSync(tmp, archivo);
        } catch (e) {
            log.warn(`[REGISTRO] No se pudo guardar la copia en disco: ${e.message}`);
            try { fs.rmSync(`${archivo}.tmp-${process.pid}`, { force: true }); } catch { /* nada que limpiar */ }
        }
    }

    function cargar(docs) {
        mapa.clear();
        for (const d of docs) mapa.set(d.id, copia(d));
    }

    async function conectarMongo() {
        const c = await conectar();
        await c.createIndex({ id: 1 }, { unique: true, name: 'id_unico' });
        // Un puerto es único dentro de cada host (cada host tiene su rango 25565-26000). Reemplaza al índice viejo, único por
        // puerto en todos los hosts: se borra si existe (un índice que no existe no es error).
        if (typeof c.dropIndex === 'function') await c.dropIndex('puerto_unico').catch(() => {});
        await c.createIndex({ host: 1, port: 1 }, { unique: true, name: 'host_puerto_unico', partialFilterExpression: { port: { $type: 'number' } } });
        await c.createIndex({ dueno_uid: 1 }, { name: 'por_dueno' });
        const docs = await c.find({}, { projection: { _id: 0 } }).toArray();
        const enArchivo = desdeArchivo(leerArchivo());
        // Seguro: si Mongo está vacío pero la copia en disco tiene servidores, falta correr la migración. No se pisa nada.
        if (docs.length === 0 && enArchivo.length > 0) {
            throw new Error(`MongoDB no tiene servidores y projects.json tiene ${enArchivo.length}: falta la migración (scripts/migrar-projects-a-mongo.js)`);
        }
        coleccion = c;
        cargar(docs);
        modo = 'mongo';
        guardarCopia();
    }

    function programarReintento() {
        if (temporizador || !reintentoMs) return;
        temporizador = setInterval(async () => {
            try {
                await conectarMongo();
                clearInterval(temporizador); temporizador = null;
                log.log('[REGISTRO] MongoDB respondió: sale del modo lectura.');
            } catch { /* sigue en modo lectura */ }
        }, reintentoMs);
        temporizador.unref?.();
    }

    async function iniciar() {
        try {
            await conectarMongo();
            log.log(`[REGISTRO] MongoDB: ${mapa.size} servidor(es) en memoria.`);
        } catch (e) {
            cargar(desdeArchivo(leerArchivo()));
            modo = 'lectura';
            log.warn(`[REGISTRO] MODO LECTURA: ${e.message}. Se usa la copia de projects.json (${mapa.size} servidor(es)); no se pueden crear servidores.`);
            programarReintento();
        }
        return modo;
    }

    const exigirEscritura = () => { if (modo !== 'mongo' || !coleccion) throw new SoloLectura(); };

    /** Formato viejo { uid: { servers: [...] } } armado desde la memoria (copias: modificarlas no cambia el registro). */
    function comoDB(conInternos = false) {
        const db = {};
        for (const d of mapa.values()) {
            const uid = d.dueno_uid;
            if (!db[uid]) db[uid] = { servers: [] };
            db[uid].servers.push(conInternos ? sinDatosComerciales(copia(d)) : vista(copia(d)));
        }
        return db;
    }

    function ubicar(serverId) {
        const d = mapa.get(String(serverId || ''));
        return d ? { uid: d.dueno_uid, srv: vista(copia(d)) } : null;
    }

    const deUsuario = (uid) => [...mapa.values()].filter(d => d.dueno_uid === uid).map(d => vista(copia(d)));

    /** Servidores congelados con su dueño y cuenta comercial (solo para Laravel: retención de la Zona de Hielo). */
    const congelados = () => [...mapa.values()].filter(d => d.frozen && d.status !== 'eliminado').map(d => sinDatosComerciales(copia(d)));

    async function insertar(uid, srv, { cliente_id = null, suscripcion_id = null } = {}) {
        exigirEscritura();
        if (!uid || typeof srv?.id !== 'string') throw new Error('Servidor inválido.');
        const doc = { ...sinDatosComerciales(srv), dueno_uid: uid, cliente_id: cliente_id ?? null, suscripcion_id: suscripcion_id ?? null };
        await coleccion.insertOne({ ...doc });
        mapa.set(doc.id, copia(doc));
        guardarCopia();
        return vista(copia(doc));
    }

    /** cambios: { set: {...}, unset: ['campo'] }. Devuelve false si el servidor no existe. */
    async function actualizar(serverId, { set = {}, unset = [] } = {}) {
        exigirEscritura();
        const actual = mapa.get(serverId);
        if (!actual) return false;
        const limpio = sinDatosComerciales(set);
        for (const k of INTERNOS) delete limpio[k];
        const op = {};
        if (Object.keys(limpio).length) op.$set = limpio;
        if (unset.length) op.$unset = Object.fromEntries(unset.map(k => [k, '']));
        if (!Object.keys(op).length) return true;
        await coleccion.updateOne({ id: serverId }, op);
        const nuevo = { ...actual, ...copia(limpio) };
        for (const k of unset) delete nuevo[k];
        mapa.set(serverId, nuevo);
        guardarCopia();
        return true;
    }

    async function borrar(serverId) {
        exigirEscritura();
        await coleccion.deleteOne({ id: serverId });
        const habia = mapa.delete(serverId);
        guardarCopia();
        return habia;
    }

    async function borrarDeUsuario(uid) {
        exigirEscritura();
        await coleccion.deleteMany({ dueno_uid: uid });
        for (const [id, d] of mapa) if (d.dueno_uid === uid) mapa.delete(id);
        guardarCopia();
    }

    /** Ejecuta fn de a una por vez (creaciones): la siguiente espera a que termine la anterior, falle o no. */
    function conCandado(fn) {
        const turno = cola.then(() => fn());
        cola = turno.catch(() => {});
        return turno;
    }

    return {
        iniciar, comoDB: () => comoDB(false), ubicar, deUsuario, congelados, insertar, actualizar, borrar, borrarDeUsuario, conCandado,
        modo: () => modo, cantidad: () => mapa.size, detener: () => { if (temporizador) clearInterval(temporizador); temporizador = null; },
    };
}

module.exports = { crearRegistro, desdeArchivo, sinDatosComerciales, vista, SoloLectura };
