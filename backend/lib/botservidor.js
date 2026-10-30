'use strict';
// Control del servidor desde Discord. Las dependencias se inyectan para poder probar la autorización sin Docker.
const { secretoValido } = require('./acceso');

const ACCIONES = ['estado', 'iniciar', 'detener', 'reiniciar', 'op', 'deop'];
const RE_DISCORD = /^\d{17,20}$/;
const RE_NICK = /^[A-Za-z0-9_]{3,16}$/;
const valida = (re, v) => typeof v === 'string' && re.test(v);
const RE_SERVER = /^[A-Za-z0-9_-]{1,64}$/;

/**
 * deps: { secreto, resolverUid(discordId) -> uid|null, ubicarServidor(id) -> {uid, srv}|null,
 *         acciones: { iniciar(id), detener(id), reiniciar(id) }, comando(id, srv, texto) -> salida, estado(id) -> 'running'|'stopped',
 *         permitir(clave) -> bool, auditar(evento, actor, serverId, payload) }
 */
function crearManejadorBot(deps) {
    const responder = (res, status, cuerpo) => res.status(status).json(cuerpo);

    return async function manejarBotServidor(req, res) {
        if (!secretoValido(req.headers['x-daemon-secret'], deps.secreto)) return responder(res, 403, { error: 'Acceso denegado' });

        const { discordId, serverId, accion, nick } = req.body || {};
        if (!valida(RE_DISCORD, discordId)) return responder(res, 400, { error: 'discordId inválido.' });
        if (!valida(RE_SERVER, serverId)) return responder(res, 400, { error: 'serverId inválido.' });
        if (!ACCIONES.includes(accion)) return responder(res, 400, { error: 'Acción inválida.' });
        const conNick = accion === 'op' || accion === 'deop';
        if (conNick && !valida(RE_NICK, nick)) return responder(res, 400, { error: 'Nick inválido (3 a 16 letras, números o _).' });
        if (!deps.permitir(String(discordId))) return responder(res, 429, { error: 'Demasiadas acciones seguidas. Esperá un minuto.' });

        const registrar = (resultado, extra = {}) =>
            deps.auditar(`bot.servidor.${accion}`, String(discordId), String(serverId), { accion, resultado, ...(conNick ? { nick } : {}), ...extra });

        const uid = await deps.resolverUid(String(discordId));
        if (!uid) { await registrar('denegado:no_vinculado'); return responder(res, 403, { error: 'Tu Discord no está vinculado a una cuenta.' }); }

        const hit = deps.ubicarServidor(String(serverId));
        if (!hit) return responder(res, 404, { error: 'Servidor no encontrado.' });
        // Solo el dueño de la suscripción: ni invitados ni staff por esta vía.
        if (hit.uid !== uid) { await registrar('denegado:ajeno'); return responder(res, 403, { error: 'Ese servidor no es tuyo.' }); }
        // Solo lectura: no cambia nada y informa también si la cuenta está congelada.
        if (accion === 'estado') {
            const estado = hit.srv.frozen ? 'frozen' : await deps.estado(String(serverId));
            await registrar('ok', { estado });
            return responder(res, 200, { success: true, estado });
        }
        if (hit.srv.frozen) { await registrar('denegado:congelado'); return responder(res, 423, { error: 'Tu cuenta está en Zona de Hielo. Contactá a soporte.' }); }
        if (conNick && hit.srv.edition === 'bedrock') return responder(res, 422, { error: 'Bedrock no admite /op desde acá.' });

        try {
            let mensaje;
            if (conNick) {
                const salida = await deps.comando(String(serverId), hit.srv, `${accion} ${nick}`);
                mensaje = salida || `${accion} ${nick} enviado.`;
            } else {
                mensaje = (await deps.acciones[accion](String(serverId))).message;
            }
            await registrar('ok');
            return responder(res, 200, { success: true, message: mensaje });
        } catch (e) {
            await registrar('error', { motivo: String(e.message).slice(0, 200) });
            if (e.statusCode === 409) return responder(res, 409, { error: 'El servidor está detenido. Iniciálo primero.' });
            if (e.statusCode === 404) return responder(res, 404, { error: 'El contenedor del servidor no existe.' });
            return responder(res, 500, { error: 'No se pudo completar la acción.' });
        }
    };
}

/** Lista los servidores del dueño (para el autocompletado del bot). deps: { secreto, resolverUid, listarServidores(uid) } */
function crearListadorBot(deps) {
    return async function listarBot(req, res) {
        if (!secretoValido(req.headers['x-daemon-secret'], deps.secreto)) return res.status(403).json({ error: 'Acceso denegado' });
        const discordId = (req.body || {}).discordId;
        if (!valida(RE_DISCORD, discordId)) return res.status(400).json({ error: 'discordId inválido.' });
        const uid = await deps.resolverUid(discordId);
        if (!uid) return res.status(403).json({ error: 'Tu Discord no está vinculado a una cuenta.' });
        return res.json({ success: true, servidores: deps.listarServidores(uid).map(({ id, name, edition }) => ({ id, name, edition })) });
    };
}

module.exports = { crearManejadorBot, crearListadorBot, ACCIONES, RE_NICK };
