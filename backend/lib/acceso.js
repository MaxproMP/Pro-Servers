'use strict';
// Reglas de acceso del demonio. Funciones puras: se testean con `node --test backend/test`.
const crypto = require('crypto');

const ROLES_DUENO = ['ceo', 'admin'];             // pueden operar servidores ajenos
const ROLES_STAFF = ['ceo', 'admin', 'soporte'];  // acceso a funciones del plan sin plan

/** Comparación en tiempo constante del secret compartido con Laravel. */
function secretoValido(recibido, esperado) {
    if (!esperado || typeof recibido !== 'string') return false;
    const a = Buffer.from(recibido);
    const b = Buffer.from(String(esperado));
    return a.length === b.length && crypto.timingSafeEqual(a, b);
}

/** El dueño del servidor, o un ceo/admin, puede operarlo. */
function puedeOperar(duenoUid, uid, rol) {
    return Boolean(duenoUid) && (duenoUid === uid || ROLES_DUENO.includes(rol));
}

/** Vista de un servidor ajeno para un invitado: sin datos personales del dueño ni de otros invitados. */
function vistaCompartida(srv, duenoNombre) {
    const { email, members, containerId, ...resto } = srv;
    return { ...resto, shared: true, owner: duenoNombre || null };
}

/** Gestor de archivos: el plan incluye la función "archivos" (cabecera x-funciones de Laravel), o staff. */
function accesoArchivos(funciones, rol) {
    return ROLES_STAFF.includes(rol) || String(funciones || '').split(',').map(f => f.trim()).includes('archivos');
}

/** Ventana fija en memoria por clave (uid o IP). Suficiente para un solo proceso. */
function crearLimitador(max, ventanaMs) {
    const cubetas = new Map();
    return function permitir(clave, ahora = Date.now()) {
        const c = cubetas.get(clave);
        if (!c || ahora - c.inicio >= ventanaMs) {
            cubetas.set(clave, { inicio: ahora, n: 1 });
            if (cubetas.size > 50000) {
                for (const [k, v] of cubetas) if (ahora - v.inicio >= ventanaMs) cubetas.delete(k);
            }
            return true;
        }
        c.n += 1;
        return c.n <= max;
    };
}

/** Cuántos servidores tiene una cuenta como dueña (los compartidos con ella no cuentan). Laravel lo usa para "Preparando tu servidor". */
function servidoresPropios(db, uid) {
    if (typeof uid !== 'string' || !uid || !Object.prototype.hasOwnProperty.call(db || {}, uid)) return 0;
    return Array.isArray(db[uid]?.servers) ? db[uid].servers.length : 0;
}

module.exports = {
    servidoresPropios, vistaCompartida, secretoValido, puedeOperar, accesoArchivos, crearLimitador, ROLES_STAFF };
