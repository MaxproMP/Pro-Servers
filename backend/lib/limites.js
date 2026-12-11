'use strict';
// Límites de hardware de un servidor a partir del plan que manda Laravel (tabla planes de SQL Server). Funciones puras: se
// testean con `node --test backend/test`.
//
// La RAM nunca supera 16 GB ni la RAM vendible del host: un heap mayor que la memoria real hace fallar a la JVM con
// "Not enough space (errno=12)".
// Heap de la JVM: el que fije el plan (heap_mb, de config/planes.php; Redstone: 6144 en 7168) o, si no fija ninguno, el 80 %
// de la RAM del contenedor. Siempre deja al menos HEAP_MARGEN_MB fuera del heap (metaspace, hilos, buffers nativos).

const RAM_TOPE_DURO_MB = 16384;
const RAM_FALLBACK_MB = 2048;
const HEAP_MARGEN_MB = 768;
// Jugadores máximos: los fija el plan (null en SQL = ilimitado, acotado a un techo técnico).
const JUGADORES_SIN_PLAN = 20;
const JUGADORES_TECHO = 1000;

function jugadoresDePlan(plan) {
    if (!plan) return JUGADORES_SIN_PLAN;
    if (plan.max_jugadores === null) return JUGADORES_TECHO; // null explícito = ilimitado
    const n = Number(plan.max_jugadores);
    return Number.isInteger(n) && n >= 1 ? Math.min(n, JUGADORES_TECHO) : JUGADORES_SIN_PLAN;
}

/** Tope de RAM de un contenedor en un host ({ utilMb }). */
function topeRamMb(nodo) {
    return Math.max(1024, Math.min(RAM_TOPE_DURO_MB, nodo.utilMb));
}

function heapMb(memoryMb, pedidoMb) {
    const tope = Math.max(512, memoryMb - HEAP_MARGEN_MB);
    const pedido = Number(pedidoMb);
    if (Number.isInteger(pedido) && pedido >= 512) return Math.min(pedido, tope);
    return Math.max(512, Math.min(Math.floor(memoryMb * 0.8), tope));
}

/** nodo: { utilMb, cpu } del host (lib/capacidad.js). */
function limitesDePlan(plan, nodo) {
    const pedidaMb = Number(plan?.memoria_mb);
    const valida = Number.isFinite(pedidaMb) && pedidaMb >= 512; // 0 en Docker = sin límite
    const memoryMb = Math.min(valida ? Math.floor(pedidaMb) : RAM_FALLBACK_MB, topeRamMb(nodo));
    const pedidos = Number(plan?.cpu_cores) > 0 ? Number(plan.cpu_cores) : 1;
    return {
        plan: plan?.nombre || null,
        memoryMb,
        memoriaPlanMb: valida ? Math.floor(pedidaMb) : null, // lo contratado, para auditar el recorte
        maxPlayers: jugadoresDePlan(plan),
        cpuCores: Math.min(pedidos, nodo.cpu), // Docker rechaza más CPUs de las que tiene el host
        storageGb: Number(plan?.almacenamiento_gb) > 0 ? Number(plan.almacenamiento_gb) : null, // informativo: no se aplica cuota de disco
        heapMb: heapMb(memoryMb, plan?.heap_mb),
    };
}

module.exports = { limitesDePlan, topeRamMb, jugadoresDePlan, RAM_FALLBACK_MB, RAM_TOPE_DURO_MB, HEAP_MARGEN_MB };
