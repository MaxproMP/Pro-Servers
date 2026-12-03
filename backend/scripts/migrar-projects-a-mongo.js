#!/usr/bin/env node
'use strict';
/**
 * Migración de una sola vez: servidores de data/projects.json → colección "servidores" de MongoDB.
 *
 * Uso (dentro del contenedor backend, que ya tiene DB_DSN y DB_DATABASE_MONGO):
 *   node scripts/migrar-projects-a-mongo.js              → SIMULA: muestra qué haría, no escribe nada
 *   node scripts/migrar-projects-a-mongo.js --aplicar    → escribe
 *   node scripts/migrar-projects-a-mongo.js --archivo=/ruta/projects.json
 *
 * - Quita el correo del cliente (dato comercial: vive en Azure SQL).
 * - Nunca pisa un servidor que ya esté en Mongo (mismo id) ni repite un puerto ya usado: esos se informan y se saltean.
 * - cliente_id y suscripcion_id quedan en null: projects.json no los tiene. Se completan a mano desde Azure SQL si hace falta.
 * - No borra ni modifica projects.json.
 * No imprime la cadena de conexión.
 */
const fs = require('fs');
const path = require('path');
const { desdeArchivo } = require('../lib/registro');

/** Qué se insertaría: documentos nuevos y los salteados (id o puerto ya existentes, o puerto repetido en el archivo). */
function planMigracion(json, existentes) {
    const ids = new Set(existentes.map(d => d.id));
    const puertos = new Set(existentes.map(d => d.port).filter(p => typeof p === 'number'));
    const insertar = [];
    const salteados = [];
    for (const doc of desdeArchivo(json)) {
        if (ids.has(doc.id)) { salteados.push({ id: doc.id, motivo: 'ya está en MongoDB' }); continue; }
        if (typeof doc.port === 'number' && puertos.has(doc.port)) { salteados.push({ id: doc.id, motivo: `puerto ${doc.port} ya usado` }); continue; }
        ids.add(doc.id);
        if (typeof doc.port === 'number') puertos.add(doc.port);
        insertar.push(doc);
    }
    return { insertar, salteados };
}

async function main(argv = process.argv.slice(2), env = process.env, log = console) {
    const aplicar = argv.includes('--aplicar');
    const archivo = (argv.find(a => a.startsWith('--archivo=')) || '').slice(10) || path.join(__dirname, '..', 'data', 'projects.json');
    const uri = env.MONGO_URI_SERVIDORES || env.DB_DSN;
    const base = env.MONGO_DB_SERVIDORES || env.DB_DATABASE_MONGO;
    if (!uri || !base) { log.error('Faltan DB_DSN o DB_DATABASE_MONGO.'); return 2; }
    if (!fs.existsSync(archivo)) { log.error(`No existe ${archivo}.`); return 2; }

    const json = JSON.parse(fs.readFileSync(archivo, 'utf8'));
    const { MongoClient } = require('mongoose').mongo;
    const cliente = new MongoClient(uri, { serverSelectionTimeoutMS: 10000, appName: 'proservers-migracion' });
    try {
        await cliente.connect();
        const col = cliente.db(base).collection('servidores');
        const existentes = await col.find({}, { projection: { _id: 0, id: 1, port: 1 } }).toArray();
        const { insertar, salteados } = planMigracion(json, existentes);
        log.log(`${aplicar ? 'APLICANDO' : 'SIMULACIÓN'} · archivo: ${archivo} · en Mongo: ${existentes.length} · a insertar: ${insertar.length} · salteados: ${salteados.length}`);
        for (const d of insertar) log.log(`  + ${d.id} (dueño ${String(d.dueno_uid).slice(0, 6)}…, puerto ${d.port ?? '—'}, estado ${d.status ?? '—'})`);
        for (const s of salteados) log.log(`  = ${s.id}: ${s.motivo}`);
        if (aplicar && insertar.length) {
            await col.createIndex({ id: 1 }, { unique: true, name: 'id_unico' });
            await col.createIndex({ port: 1 }, { unique: true, name: 'puerto_unico', partialFilterExpression: { port: { $type: 'number' } } });
            await col.createIndex({ dueno_uid: 1 }, { name: 'por_dueno' });
            const r = await col.insertMany(insertar.map(d => ({ ...d })), { ordered: false });
            log.log(`Insertados: ${r.insertedCount}.`);
        }
        if (!aplicar) log.log('No se escribió nada. Para aplicar: --aplicar');
        return 0;
    } finally {
        await cliente.close().catch(() => {});
    }
}

if (require.main === module) {
    main().then((c) => process.exit(c)).catch((e) => { console.error('Error:', e.message.split('\n')[0]); process.exit(1); });
}

module.exports = { planMigracion, main };
