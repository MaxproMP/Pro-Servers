'use strict';
// Datos de los eventos de auditoría de acciones sobre un servidor (encendido, consola, clonado). Funciones puras: el
// actor va como actor_id del evento; acá se agrega el dueño y con qué rol actuó el actor.

/** 'dueno', 'invitado' (miembro con acceso compartido) o 'staff' (ceo/admin operando un servidor ajeno). */
function rolActor({ actorUid, duenoUid, miembro }) {
    if (miembro) return 'invitado';
    return actorUid && duenoUid && actorUid !== duenoUid ? 'staff' : 'dueno';
}

/** Base común: dueño y rol del actor (req.uid + req.servidor de exigirPropiedad). */
function base(req) {
    const duenoUid = req?.servidor?.uid ?? null;
    return { dueno_uid: duenoUid, rol: rolActor({ actorUid: req?.uid, duenoUid, miembro: Boolean(req?.servidor?.miembro) }) };
}

/** server.power.*: si salió bien y, si no, solo el código de error (nunca el mensaje, que puede traer rutas o datos). */
function datosEnergia(req, ok, error) {
    return { ...base(req), ok: Boolean(ok), ...(ok ? {} : { error: String(error?.statusCode || error?.code || 'error').slice(0, 40) }) };
}

/**
 * Primera palabra del comando de consola, sin '/' inicial y en minúsculas: nunca argumentos ni el texto completo (pueden
 * llevar contraseñas de plugins o nombres de jugadores). Si no parece un nombre de comando, '(otro)'.
 */
function primeraPalabra(comando) {
    const p = String(comando ?? '').trim().split(/\s+/)[0].replace(/^\/+/, '').toLowerCase();
    return /^[a-z0-9_:.-]{1,40}$/.test(p) ? p : '(otro)';
}

/** server.console.command */
function datosComando(req, comando, ok) {
    return { ...base(req), comando: primeraPalabra(comando), ok: Boolean(ok) };
}

/** server.cloned: origen y servidor nuevo (el deploy del nuevo se audita aparte con server.deploy.*). */
function datosClon(req, origenId, nuevoId) {
    return { ...base(req), origen: origenId ?? null, nuevo: nuevoId ?? null };
}

module.exports = { rolActor, primeraPalabra, datosEnergia, datosComando, datosClon };
