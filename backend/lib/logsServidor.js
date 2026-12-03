'use strict';
/**
 * Fotos del log de consola en MongoDB (colección "logs_servidor"). No se guarda el log en vivo: solo las últimas líneas en
 * cuatro momentos (apagado, caída, reinicio y análisis de Mine AI). Un índice TTL las borra a los 30 días.
 * Una foto nunca interrumpe la acción del usuario: si Mongo falla se registra un aviso y se sigue.
 */
const MOTIVOS = ['apagado', 'caida', 'reinicio', 'mine_ai'];
const DIAS = 30;
const LINEAS = 300;
const MAX_BYTES = 64 * 1024;
const SALIDAS_NORMALES = new Set(['0', '143']); // 0 = Minecraft se cerró bien; 143 = SIGTERM (docker stop)

/** Texto legible: sin códigos de color ni bytes de control, y con tope de tamaño (se conserva el final). */
function limpiar(texto) {
    let t = String(texto || '').replace(/\x1b\[[0-9;]*[A-Za-z]/g, '').replace(/[\x00-\x08\x0b\x0c\x0e-\x1f]/g, '');
    if (Buffer.byteLength(t, 'utf8') > MAX_BYTES) t = Buffer.from(t, 'utf8').subarray(-MAX_BYTES).toString('utf8').replace(/^�+/, '');
    return t;
}

/**
 * Evento de Docker → ¿es una caída? Solo contenedores mc-*, "die" con código anormal u "oom", y que no los haya detenido el
 * propio demonio (apagar, reiniciar, borrar, congelar o recrear por ajustes). Devuelve { serverId, codigo } o null.
 */
function esCaida(evento, paradasPropias, ahora = Date.now()) {
    const nombre = String(evento?.Actor?.Attributes?.name || '');
    if (evento?.Type !== 'container' || !nombre.startsWith('mc-')) return null;
    const serverId = nombre.slice(3);
    const hasta = paradasPropias.get(serverId);
    if (hasta && hasta > ahora) return null;
    const codigo = String(evento.Actor.Attributes.exitCode ?? '');
    if (evento.Action === 'oom') return { serverId, codigo: 'oom' };
    if (evento.Action === 'die' && !SALIDAS_NORMALES.has(codigo)) return { serverId, codigo };
    return null;
}

/** deps: { conectar: async () => coleccion, leerLog: async (serverId, lineas) => string, duenoDe: (serverId) => uid|null, log } */
function crearLogsServidor({ conectar, leerLog, duenoDe = () => null, log = console }) {
    let coleccion = null;
    let conectando = null;

    async function iniciar() {
        if (coleccion) return true;
        if (!conectando) {
            conectando = (async () => {
                const c = await conectar();
                await c.createIndex({ creado_at: 1 }, { expireAfterSeconds: DIAS * 86400, name: 'ttl_30_dias' });
                await c.createIndex({ servidor_id: 1, creado_at: -1 }, { name: 'por_servidor' });
                coleccion = c;
            })().finally(() => { conectando = null; });
        }
        try { await conectando; return true; } catch (e) { log.warn(`[LOGS] MongoDB no disponible para las fotos del log: ${e.message}`); return false; }
    }

    /** Guarda una foto. texto: el log ya leído (Mine AI); si falta, se leen las últimas líneas del contenedor. */
    async function foto(serverId, motivo, { texto = null, codigo = null } = {}) {
        if (!MOTIVOS.includes(motivo) || !/^[a-z0-9-]{1,64}$/.test(String(serverId || ''))) return false;
        try {
            if (!(await iniciar())) return false;
            const t = limpiar(texto ?? await leerLog(serverId, LINEAS));
            await coleccion.insertOne({
                servidor_id: serverId, dueno_uid: duenoDe(serverId), motivo, codigo_salida: codigo,
                lineas: t ? t.split('\n').length : 0, texto: t, creado_at: new Date(),
            });
            return true;
        } catch (e) {
            log.warn(`[LOGS] No se pudo guardar la foto (${motivo}) de ${serverId}: ${e.message}`);
            return false;
        }
    }

    return { iniciar, foto };
}

module.exports = { crearLogsServidor, esCaida, limpiar, MOTIVOS, DIAS, LINEAS, MAX_BYTES };
