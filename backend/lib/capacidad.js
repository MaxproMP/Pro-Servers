'use strict';
// Capacidad del nodo y cupo de servidores por cuenta. Funciones puras: se testean con `node --test backend/test`.
//
// La capacidad sale del entorno (NODE_RAM_MB, NODE_CPU, NODE_RAM_RESERVA_MB); lo que no se configura se toma del host.
// Lo asignado es la suma de los límites de TODOS los servidores registrados (corriendo, detenidos, congelados o en
// creación), porque un servidor detenido puede volver a encenderse y su RAM sigue comprometida.

const os = require('os');

const RESERVA_RAM_POR_DEFECTO_MB = 1024; // para el sistema y los servicios de la plataforma

const positivo = (v) => { const n = Number(v); return v !== '' && v != null && Number.isFinite(n) && n > 0 ? n : null; };

/** @returns {{ramMb: number, cpu: number, reservaMb: number, utilMb: number}} utilMb = RAM vendible a servidores de juego */
function capacidadDelNodo(env = process.env, host = { ramMb: Math.floor(os.totalmem() / 1048576), cpu: os.cpus().length }) {
    const ramMb = Math.floor(positivo(env.NODE_RAM_MB) ?? host.ramMb);
    const cpu = positivo(env.NODE_CPU) ?? host.cpu;
    const r = env.NODE_RAM_RESERVA_MB;
    const reservaMb = r !== '' && r != null && Number.isFinite(Number(r)) && Number(r) >= 0 ? Math.floor(Number(r)) : RESERVA_RAM_POR_DEFECTO_MB;
    return { ramMb, cpu, reservaMb, utilMb: Math.max(0, ramMb - reservaMb) };
}

/** Un servidor marcado 'fallido' (lib/limpiador.js) ya no ocupa RAM, CPU ni cupo: su contenedor quedó detenido. */
const ocupa = (s) => s?.status !== 'fallido';

/**
 * RAM y CPU ya comprometidas por los servidores registrados. `ramPorDefectoMb`: servidores viejos sin límites guardados.
 * `filtro` (opcional): solo los servidores de un host.
 */
function asignado(db, ramPorDefectoMb = 2048, filtro = null) {
    let ramMb = 0, cpu = 0, servidores = 0;
    for (const d of Object.values(db || {})) {
        for (const s of d.servers || []) {
            if (!ocupa(s) || (filtro && !filtro(s))) continue;
            ramMb += Number(s.limits?.memoryMb) > 0 ? Number(s.limits.memoryMb) : ramPorDefectoMb;
            cpu += Number(s.limits?.cpuCores) > 0 ? Number(s.limits.cpuCores) : 1;
            servidores += 1;
        }
    }
    return { ramMb, cpu, servidores };
}

/**
 * Decide si se puede crear un servidor. null = puede; si no, { status, message, codigo }.
 * Orden: plan (402) → cupo por suscripción (409) → capacidad del nodo (503).
 * `plan` lo manda Laravel (nunca el navegador); `plan.servidores_max` = suscripciones vigentes de la cuenta (1 servidor c/u).
 * `limites` = lo que se aplicaría al contenedor (salida de limitesDePlan).
 */
function evaluarDespliegue({ db, uid, plan, limites, nodo, ramPorDefectoMb = 2048, enHost = null }) {
    if (!plan || typeof plan !== 'object' || Array.isArray(plan)) {
        return { status: 402, codigo: 'plan_requerido', message: 'Necesitás un plan activo para desplegar un servidor.' };
    }
    if (!(Number(plan.memoria_mb) >= 512) || !(Number(plan.cpu_cores) > 0)) {
        return { status: 422, codigo: 'plan_invalido', message: 'Tu plan no define RAM y CPU. Avisá a soporte.' };
    }

    const cupo = Number.isInteger(plan.servidores_max) && plan.servidores_max >= 0 ? plan.servidores_max : 1;
    const propios = (db?.[uid]?.servers || []).filter(ocupa).length;
    if (propios >= cupo) {
        return {
            status: 409, codigo: 'cupo_agotado',
            message: cupo <= 1
                ? 'Tu plan incluye 1 servidor y ya tenés uno. Eliminalo o contratá otro plan para crear uno nuevo.'
                : `Tu cuenta ya usa los ${cupo} servidores que incluyen sus planes.`,
        };
    }

    // El plan entero tiene que entrar en la RAM vendible del host: si no, se rechaza en vez de crear el servidor achicado
    // (limitesDePlan recortaría memoryMb a utilMb y el cliente tendría menos RAM que la contratada). Por host: reserva.js
    // prueba el siguiente.
    if (Number(plan.memoria_mb) > nodo.utilMb) {
        return {
            status: 503, codigo: 'sin_capacidad',
            message: 'Sin capacidad disponible en el nodo en este momento. Probá más tarde o contactá a soporte.',
        };
    }

    const usado = asignado(db, ramPorDefectoMb, enHost);
    if (usado.ramMb + limites.memoryMb > nodo.utilMb || usado.cpu + limites.cpuCores > nodo.cpu + 1e-9) {
        return {
            status: 503, codigo: 'sin_capacidad',
            message: 'Sin capacidad disponible en el nodo en este momento. Probá más tarde o contactá a soporte.',
        };
    }
    return null;
}

/**
 * Primer puerto TCP libre del rango 25565-26000 según el registro ({ uid: { servers } }), o null si no queda ninguno: 25565
 * si el host no tiene servidores, si no el siguiente libre. `filtro` (opcional): solo cuentan los servidores de un host
 * (cada host tiene su propio rango). Los 'fallido' conservan su puerto: su registro y su contenedor detenido siguen.
 */
function puertoLibre(db, filtro = null) {
    const usados = new Set();
    for (const d of Object.values(db || {})) for (const srv of d.servers || []) if (srv.port && (!filtro || filtro(srv))) usados.add(srv.port);
    for (let p = 25565; p <= 26000; p++) if (!usados.has(p)) return p;
    return null;
}

module.exports = { capacidadDelNodo, asignado, evaluarDespliegue, puertoLibre, RESERVA_RAM_POR_DEFECTO_MB };
