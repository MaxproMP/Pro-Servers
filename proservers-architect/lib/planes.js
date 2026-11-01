'use strict';
const crypto = require('crypto');

const TTL_PLAN_MS = 30 * 60 * 1000;

/** Planes generados, en memoria: los guarda quien los pidió, duran 30 minutos y solo ese usuario los aplica. */
function crearPlanes({ ttlMs = TTL_PLAN_MS, ahora = Date.now } = {}) {
    const mapa = new Map();
    const limpiar = () => { for (const [id, p] of mapa) if (p.vence <= ahora()) mapa.delete(id); };
    return {
        guardar(userId, plan) {
            limpiar();
            const id = crypto.randomBytes(4).toString('hex');
            mapa.set(id, { userId, plan, vence: ahora() + ttlMs });
            return id;
        },
        obtener(id, userId) {
            limpiar();
            const p = mapa.get(id);
            if (!p) return { ok: false, motivo: 'inexistente' };
            if (p.userId !== userId) return { ok: false, motivo: 'ajeno' };
            return { ok: true, plan: p.plan };
        },
        quitar(id) { mapa.delete(id); },
    };
}

module.exports = { crearPlanes };
