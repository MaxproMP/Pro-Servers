'use strict';
// Hosts de juego: las máquinas donde corren los contenedores de Minecraft.
//
// Hoy hay uno solo (el motor de contenedores local del demonio, en la VPS), pero la reserva ya trabaja con una lista y
// elige por capacidad, para poder sumar hosts sin rehacer la lógica. Cada servidor guarda en el registro su host ("host")
// y cómo se conecta el jugador ("red"):
//   directa  el host tiene IP pública: el jugador entra a IP_PUBLICA:puerto. No se crea agente playit.
//   playit   el host no tiene IP pública: se crea el agente playit-<id> como antes.
// Los servidores viejos sin "host" pertenecen al primer host de la lista; sin "red", usan playit (no se tocan).
//
// Entorno: NODE_HOST_ID (id del host, por defecto "local"), PUBLIC_IP (IP pública; vacía = sin IP pública),
// MC_BIND_IP (IP local donde se publican los puertos; por defecto PUBLIC_IP), más NODE_RAM_MB, NODE_CPU y
// NODE_RAM_RESERVA_MB para la capacidad (lib/capacidad.js).

const net = require('net');
const capacidad = require('./capacidad');

const HOST_POR_DEFECTO = 'local';
const ID_RE = /^[a-z0-9][a-z0-9_.-]{0,40}$/i;

function ipOpcional(valor, nombre) {
    const v = String(valor ?? '').trim();
    if (!v) return null;
    if (!net.isIP(v)) throw new Error(`${nombre} no es una IP válida.`);
    return v;
}

/** Lista de hosts a partir del entorno (hoy, uno). `host` permite fijar RAM y CPU físicas en las pruebas. */
function hostsDesdeEntorno(env = process.env, host) {
    const id = String(env.NODE_HOST_ID ?? '').trim() || HOST_POR_DEFECTO;
    if (!ID_RE.test(id)) throw new Error('NODE_HOST_ID inválido.');
    const ipPublica = ipOpcional(env.PUBLIC_IP, 'PUBLIC_IP');
    const ipBind = ipOpcional(env.MC_BIND_IP, 'MC_BIND_IP') || ipPublica;
    return [{
        id,
        ipPublica,
        ipBind,
        red: ipPublica ? 'directa' : 'playit',
        capacidad: host ? capacidad.capacidadDelNodo(env, host) : capacidad.capacidadDelNodo(env),
    }];
}

/** Id del host de un servidor (los viejos sin "host" quedan en el host por defecto). */
const hostDe = (srv, porDefecto) => srv?.host || porDefecto;

/** Cómo se conecta el jugador a un servidor ya creado. Sin "red" guardada es un servidor viejo: playit. */
const redDe = (srv) => (srv?.red === 'directa' ? 'directa' : 'playit');

/**
 * Hosts ordenados por RAM libre (de mayor a menor; a igual RAM, el orden de la lista). La reserva prueba en ese orden y se
 * queda con el primero donde entra el servidor.
 */
function ordenarPorLibre({ db, hosts, ramPorDefectoMb = 2048 }) {
    const porDefecto = hosts[0]?.id;
    return hosts
        .map((h, i) => {
            const usado = capacidad.asignado(db, ramPorDefectoMb, (s) => hostDe(s, porDefecto) === h.id);
            return { h, i, libreMb: h.capacidad.utilMb - usado.ramMb };
        })
        .sort((a, b) => b.libreMb - a.libreMb || a.i - b.i)
        .map(x => x.h);
}

module.exports = { hostsDesdeEntorno, hostDe, redDe, ordenarPorLibre, HOST_POR_DEFECTO };
