'use strict';
// Limpiador de servidores atascados.
//
// Un servidor que sigue en 'deploying' más de 30 minutos (desde createdAt) o en 'error' más de 15 (desde errorAt; los viejos
// sin errorAt, desde createdAt) pasa a 'fallido': se detiene su contenedor (no se borra) y deja de ocupar RAM, CPU y el cupo
// de la cuenta (lib/capacidad.js). Conserva su puerto y su registro: el cliente lo puede eliminar desde el panel.
// Cada servidor marcado deja un evento de auditoría (server.deploy.stuck_failed).
//
// Entorno: LIMPIADOR_ATASCADOS=false lo desactiva. LIMPIADOR_DEPLOY_MIN y LIMPIADOR_ERROR_MIN cambian los plazos.

const MIN = 60000;

const entero = (v, def) => { const n = Number(v); return v != null && v !== '' && Number.isInteger(n) && n > 0 ? n : def; };

function opcionesDesdeEntorno(env = process.env) {
    return {
        activo: String(env.LIMPIADOR_ATASCADOS ?? '').trim().toLowerCase() !== 'false',
        deployMin: entero(env.LIMPIADOR_DEPLOY_MIN, 30),
        errorMin: entero(env.LIMPIADOR_ERROR_MIN, 15),
        intervaloMs: 5 * MIN,
    };
}

/** Motivo por el que un servidor está atascado, o null. */
function motivoAtascado(s, ahora, { deployMin = 30, errorMin = 15 } = {}) {
    const desde = (iso) => { const t = Date.parse(iso || ''); return Number.isFinite(t) ? ahora - t : null; };
    if (s?.status === 'deploying') {
        const ms = desde(s.createdAt);
        return ms !== null && ms > deployMin * MIN ? `deploying más de ${deployMin} min` : null;
    }
    if (s?.status === 'error') {
        const ms = desde(s.errorAt || s.createdAt);
        return ms !== null && ms > errorMin * MIN ? `error más de ${errorMin} min` : null;
    }
    return null;
}

/**
 * deps: { registro, detener: async (srv) => void, auditar: (evento, uid, serverId, datos) => void, log, reloj, opciones }
 * pasada() revisa todo el registro una vez y devuelve los servidores marcados.
 */
function crearLimpiador({ registro, detener, auditar = () => {}, log = console, reloj = () => Date.now(), opciones = {} }) {
    async function pasada() {
        if (registro.modo() !== 'mongo') return []; // en modo lectura no se puede escribir el registro
        const ahora = reloj();
        const candidatos = Object.values(registro.comoDB()).flatMap(d => d.servers || []).filter(s => motivoAtascado(s, ahora, opciones));
        const marcados = [];
        for (const c of candidatos) {
            // Con el candado y releyendo: un borrado o el final de un deploy pudieron cambiarlo mientras tanto.
            const hecho = await registro.conCandado(async () => {
                const actual = registro.ubicar(c.id);
                const motivo = actual && motivoAtascado(actual.srv, ahora, opciones);
                if (!motivo) return null;
                const set = { status: 'fallido', fallidoAt: new Date(ahora).toISOString(), fallidoMotivo: motivo, estadoPrevio: actual.srv.status };
                await registro.actualizar(c.id, { set });
                return { uid: actual.uid, srv: { ...actual.srv, ...set }, motivo };
            }).catch((e) => { log.warn(`[LIMPIADOR] No se pudo marcar ${c.id}: ${e.message}`); return null; });
            if (!hecho) continue;

            let errorDetener = null;
            try { await detener(hecho.srv); } catch (e) { errorDetener = e.message; }
            log.warn(`[LIMPIADOR] ${c.id} marcado como fallido (${hecho.motivo})${errorDetener ? `; no se pudo detener: ${errorDetener}` : ''}.`);
            auditar('server.deploy.stuck_failed', hecho.uid, c.id, { motivo: hecho.motivo, estadoPrevio: hecho.srv.estadoPrevio, errorDetener });
            marcados.push(c.id);
        }
        return marcados;
    }

    return { pasada };
}

module.exports = { crearLimpiador, motivoAtascado, opcionesDesdeEntorno };
