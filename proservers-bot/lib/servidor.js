'use strict';
const crypto = require('crypto');

const TTL_CONFIRMACION_MS = 60 * 1000;

/**
 * Confirmaciones de acciones destructivas: un solo uso, vencen a los 60 s y solo las confirma quien las pidió.
 * consumir() -> { ok: true, datos } | { ok: false, motivo: 'inexistente' | 'expirada' | 'ajena' }
 */
function crearConfirmaciones({ ttlMs = TTL_CONFIRMACION_MS, ahora = Date.now } = {}) {
    const pendientes = new Map();
    const limpiar = () => { for (const [t, p] of pendientes) if (p.vence <= ahora()) pendientes.delete(t); };
    return {
        crear(userId, datos) {
            limpiar();
            const token = crypto.randomBytes(8).toString('hex');
            pendientes.set(token, { userId, datos, vence: ahora() + ttlMs });
            return token;
        },
        consumir(token, userId) {
            const p = pendientes.get(token);
            if (!p) return { ok: false, motivo: 'inexistente' };
            if (p.vence <= ahora()) { pendientes.delete(token); return { ok: false, motivo: 'expirada' }; }
            if (p.userId !== userId) return { ok: false, motivo: 'ajena' }; // el token sigue vivo para quien lo pidió
            pendientes.delete(token);
            return { ok: true, datos: p.datos };
        },
        cancelar(token, userId) {
            const p = pendientes.get(token);
            if (p && p.userId === userId) pendientes.delete(token);
        },
        get tamano() { limpiar(); return pendientes.size; },
    };
}

const MENSAJES_ERROR = {
    400: 'Los datos no son válidos. Revisá el nick (3 a 16 letras, números o _).',
    403: 'No tenés permiso: tu Discord no está vinculado (usá **/vincular**) o ese servidor no es tuyo.',
    404: 'No encontré ese servidor.',
    409: 'El servidor está detenido. Iniciálo primero con **/servidor iniciar**.',
    422: 'Esa acción no está disponible para este tipo de servidor.',
    423: 'Tu cuenta está en Zona de Hielo. Contactá a soporte.',
    429: 'Demasiadas acciones seguidas. Esperá un minuto.',
};

/** Texto para el usuario según la respuesta del daemon. Nunca expone detalles internos. */
function mensajeError(status) {
    return `❌ ${MENSAJES_ERROR[status] || 'No pudimos completar la acción ahora. Probá de nuevo en unos minutos.'}`;
}

/** POST al daemon con el secreto compartido. Devuelve { status, cuerpo }. */
async function llamarDaemon(baseUrl, secreto, ruta, cuerpo, fetchFn = fetch) {
    try {
        const r = await fetchFn(`${baseUrl}${ruta}`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'x-daemon-secret': secreto || '' },
            body: JSON.stringify(cuerpo),
            signal: AbortSignal.timeout(45000), // iniciar/reiniciar pueden tardar
        });
        return { status: r.status, cuerpo: await r.json().catch(() => ({})) };
    } catch {
        return { status: 0, cuerpo: {} };
    }
}

module.exports = { crearConfirmaciones, mensajeError, llamarDaemon, TTL_CONFIRMACION_MS };
