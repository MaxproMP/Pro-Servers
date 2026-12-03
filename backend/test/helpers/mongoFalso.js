'use strict';
/** Colección de MongoDB en memoria para pruebas: índices únicos (con filtro parcial por número), demora y fallas a pedido. */
function coleccionFalsa({ demoraMs = 0 } = {}) {
    const docs = [];
    const unicos = [];
    const indices = [];
    const estado = { demoraMs, fallar: false, inserciones: 0 };
    const esperar = () => new Promise(r => setTimeout(r, estado.demoraMs));
    const coincide = (d, filtro) => Object.entries(filtro).every(([k, v]) => d[k] === v);
    const revisar = async () => { await esperar(); if (estado.fallar) throw new Error('mongo caído (simulado)'); };

    return {
        estado, docs, indices,
        async createIndex(campos, opciones = {}) {
            indices.push({ campos, opciones });
            if (opciones.unique) unicos.push({ campo: Object.keys(campos)[0], soloNumeros: !!opciones.partialFilterExpression });
            return opciones.name;
        },
        find() { return { toArray: async () => { await revisar(); return docs.map(d => { const c = JSON.parse(JSON.stringify(d)); delete c._id; return c; }); } }; },
        async insertOne(doc) {
            await revisar();
            for (const u of unicos) {
                const v = doc[u.campo];
                if (u.soloNumeros && typeof v !== 'number') continue;
                if (docs.some(d => d[u.campo] === v)) { const e = new Error(`E11000 duplicate key ${u.campo}`); e.code = 11000; throw e; }
            }
            docs.push(structuredClone(doc)); // como Mongo: conserva las fechas
            estado.inserciones++;
            return { acknowledged: true };
        },
        async updateOne(filtro, op) {
            await revisar();
            const d = docs.find(x => coincide(x, filtro));
            if (!d) return { matchedCount: 0 };
            Object.assign(d, JSON.parse(JSON.stringify(op.$set || {})));
            for (const k of Object.keys(op.$unset || {})) delete d[k];
            return { matchedCount: 1 };
        },
        async deleteOne(filtro) { await revisar(); const i = docs.findIndex(x => coincide(x, filtro)); if (i >= 0) docs.splice(i, 1); return { deletedCount: i >= 0 ? 1 : 0 }; },
        async deleteMany(filtro) { await revisar(); let n = 0; for (let i = docs.length - 1; i >= 0; i--) if (coincide(docs[i], filtro)) { docs.splice(i, 1); n++; } return { deletedCount: n }; },
    };
}

const logMudo = { log() {}, warn() {}, error() {} };

module.exports = { coleccionFalsa, logMudo };
