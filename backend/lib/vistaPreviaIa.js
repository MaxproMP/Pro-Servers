'use strict';
/**
 * Vista previa de Mine AI: el log ya anonimizado que vio el administrador queda guardado unos minutos con un id.
 * La consulta confirmada manda exactamente ese texto (no se vuelve a leer el log) y el id se usa una sola vez.
 */
const crypto = require('crypto');

function crearVistasPrevias({ ttlMs = 10 * 60 * 1000, max = 500, ahora = () => Date.now() } = {}) {
    const vistas = new Map(); // id -> { serverId, texto, vence }

    const limpiar = () => {
        const t = ahora();
        for (const [id, v] of vistas) if (v.vence <= t) vistas.delete(id);
        while (vistas.size >= max) vistas.delete(vistas.keys().next().value); // la más vieja primero
    };

    return {
        guardar(serverId, texto) {
            limpiar();
            const id = crypto.randomUUID();
            vistas.set(id, { serverId, texto, vence: ahora() + ttlMs });
            return id;
        },
        /** El texto de la vista si existe, no venció y es de ese servidor; null si no. La vista se consume. */
        tomar(serverId, id) {
            const v = vistas.get(String(id || ''));
            if (!v || v.serverId !== serverId) return null;
            vistas.delete(id);
            return v.vence > ahora() ? v.texto : null;
        },
        cantidad: () => vistas.size,
    };
}

module.exports = { crearVistasPrevias };
