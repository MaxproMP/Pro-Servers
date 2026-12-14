'use strict';
// ¿Hay lugar para un plan? Lo consulta Laravel en el checkout antes de crear el cobro (GET /api/capacidad), para no cobrar un
// plan cuyo servidor después no se puede crear. Función pura: se testea con `node --test backend/test`.
//
// Solo RAM y CPU de los hosts; no mira cupo ni plan vigente (eso lo resuelve Laravel). El plan entero tiene que entrar en la
// RAM vendible del host (sin recortarlo). Un pago nuevo reemplaza el plan del cliente y sus servidores pasan a los límites
// del plan pagado (apply-limits): sus servidores no se suman, se reemplazan, y tienen que entrar en el host donde ya están.

const { asignado } = require('./capacidad');
const { hostDe } = require('./hosts');
const { limitesDePlan } = require('./limites');

const ocupa = (s) => s?.status !== 'fallido';

/** plan: { memoria_mb, cpu_cores }. uid: dueño (firebase_uid) o null. hosts: lista de lib/hosts.js. */
function hayLugar({ db, uid, plan, hosts, ramPorDefectoMb = 2048 }) {
    if (!hosts?.length) return false;
    const porDefecto = hosts[0].id;
    const propios = (uid ? db?.[uid]?.servers || [] : []).filter(ocupa);
    const idsPropios = new Set(propios.map(s => s.id));
    const propiosEn = (h) => propios.filter(s => hostDe(s, porDefecto) === h.id).length;
    // Con servidores, el plan nuevo se aplica a todos los del cliente, en sus hosts; sin servidores, se crea uno donde entre.
    const candidatos = propios.length ? hosts.filter(h => propiosEn(h) > 0) : hosts;

    return candidatos.some(h => {
        const nodo = h.capacidad;
        if (Number(plan.memoria_mb) > nodo.utilMb) return false;
        const l = limitesDePlan(plan, nodo);
        const n = Math.max(1, propiosEn(h));
        const otros = asignado(db, ramPorDefectoMb, s => hostDe(s, porDefecto) === h.id && !idsPropios.has(s.id));
        return otros.ramMb + n * l.memoryMb <= nodo.utilMb && otros.cpu + n * l.cpuCores <= nodo.cpu + 1e-9;
    });
}

module.exports = { hayLugar };
