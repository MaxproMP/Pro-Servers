'use strict';
/**
 * Reconstruye categorías y canales del servidor DISCORD_GUILD_ID desde cero.
 *   node scripts/reconstruir.js              -> dry-run: solo imprime lo que haría (por defecto)
 *   node scripts/reconstruir.js --ejecutar   -> borra y crea de verdad
 *   node scripts/reconstruir.js --verificar  -> solo compara el servidor con la estructura esperada
 * Nunca toca roles (solo los lee) ni ids de PROTEGIDOS_IDS. Habla con la API REST de Discord sin dependencias.
 */
const path = require('path');
const { crearAuditoria } = require('../lib/auditoria');

const API = 'https://discord.com/api/v10';
const P = {
    VER: 1n << 10n, ENVIAR: 1n << 11n, HISTORIAL: 1n << 16n, CONECTAR: 1n << 20n, HABLAR: 1n << 21n,
    HILOS_PUB: 1n << 35n, HILOS_PRIV: 1n << 36n, ENVIAR_EN_HILOS: 1n << 38n,
};
const SIN_ESCRIBIR = P.ENVIAR | P.HILOS_PUB | P.HILOS_PRIV | P.ENVIAR_EN_HILOS;
const TEXTO = 0, VOZ = 2, CATEGORIA = 4;

// Categoría de estadísticas que se conserva (la actualiza ServerStats): solo se le ajusta @everyone.
const ESTADISTICAS_ID = '1543820413782466593';

const E = (nombre, extra = {}) => ({ nombre, tipo: TEXTO, ...extra });
const ESTRUCTURA = [
    { nombre: 'INFO', acceso: 'publico', canales: [E('bienvenida'), E('reglas'), E('verificación'), E('anuncios'), E('actualizaciones'), E('estado')] },
    { nombre: 'COMUNIDAD', acceso: 'publico', canales: [E('general', { escribe: true }), E('chat-es', { escribe: true }), E('enlaces'), E('sorteos', { escribe: true }), E('invitaciones', { escribe: true }), E('rw-invites'), E('autoroles')] },
    { nombre: 'SERVICIOS', acceso: 'publico', canales: [E('pagos'), E('minecraft-hosting'), E('vps'), E('dominios'), E('network-hosting'), E('teamspeak'), E('servidores-clientes'), E('comandos', { escribe: true })] },
    { nombre: 'SOPORTE', acceso: 'publico', canales: [E('tickets', { escribe: true }), E('chat-cliente', { escribe: true }), E('anuncios-clientes'), E('beneficios')] },
    { nombre: 'ALIANZAS', acceso: 'publico', canales: [E('normas-alianzas'), E('alianzas'), E('afiliación'), E('mini-alianza')] },
    { nombre: 'STAFF', acceso: 'staff', canales: [E('staff-chat'), E('staff-comandos'), E('moderación'), E('plantilla-alianzas'), { nombre: 'Staff VC', tipo: VOZ }] },
    { nombre: 'AUDITORÍA', acceso: 'staff', canales: [E('logs-roles'), E('logs-servidor'), E('logs-mensajes'), E('logs-tickets'), E('logs-canales'), E('logs-baneados')] },
];

const ow = (id, allow = 0n, deny = 0n) => ({ id, type: 0, allow: String(allow), deny: String(deny) });

/** Overwrites de una categoría o canal. everyoneId = id del @everyone (el del servidor). */
function permisos({ acceso, escribe = false, voz = false }, everyoneId, staffIds) {
    if (acceso === 'staff') {
        const staff = voz ? P.VER | P.CONECTAR | P.HABLAR : P.VER | P.ENVIAR | P.HISTORIAL;
        return [ow(everyoneId, 0n, P.VER), ...staffIds.map((id) => ow(id, staff))];
    }
    return [ow(everyoneId, P.VER | P.HISTORIAL | (escribe ? P.ENVIAR : 0n), escribe ? 0n : SIN_ESCRIBIR)];
}

/**
 * Calcula el plan: qué se borra y qué se crea. Función pura (se prueba sin red).
 * actual = canales del servidor tal como los devuelve la API. -> { borrar, conservar, crear }
 */
function planear(actual, { protegidos, everyoneId, staffIds }) {
    const prot = protegidos instanceof Set ? protegidos : new Set(protegidos);
    const borrar = actual.filter((c) => !prot.has(c.id));
    const conservar = actual.filter((c) => prot.has(c.id));
    const crear = ESTRUCTURA.map((cat) => ({
        nombre: cat.nombre, acceso: cat.acceso,
        permisos: permisos({ acceso: cat.acceso }, everyoneId, staffIds),
        canales: cat.canales.map((c) => ({ nombre: c.nombre, tipo: c.tipo, escribe: !!c.escribe, permisos: permisos({ acceso: cat.acceso, escribe: c.escribe, voz: c.tipo === VOZ }, everyoneId, staffIds) })),
    }));
    return { borrar, conservar, crear };
}

const lista = (v) => String(v || '').split(',').map((s) => s.trim()).filter(Boolean);
const pausa = (ms) => new Promise((r) => setTimeout(r, ms));

function cliente(token) {
    const H = { Authorization: `Bot ${token}`, 'Content-Type': 'application/json', 'X-Audit-Log-Reason': 'proservers-architect%3A%20reconstruir' };
    return async function api(metodo, ruta, cuerpo) {
        for (let intento = 0; intento < 5; intento++) {
            const r = await fetch(API + ruta, { method: metodo, headers: H, body: cuerpo ? JSON.stringify(cuerpo) : undefined });
            if (r.status === 429) { await pausa(((await r.json()).retry_after || 1) * 1000 + 200); continue; }
            if (!r.ok) throw new Error(`${metodo} ${ruta.replace(/\d{17,20}/g, '…')} -> HTTP ${r.status}`); // nunca se imprime el cuerpo ni cabeceras
            await pausa(350);
            return r.status === 204 ? null : r.json();
        }
        throw new Error(`${metodo} ${ruta.replace(/\d{17,20}/g, '…')} -> límite de tasa`);
    };
}

const etiqueta = (c) => (c.type === CATEGORIA ? 'categoría' : c.type === VOZ ? 'voz' : 'texto');
const nombrePerm = (o, nombresRol) => `${nombresRol.get(o.id) || o.id}:${BigInt(o.allow) ? '+' + [...Object.entries(P)].filter(([, b]) => BigInt(o.allow) & b).map(([n]) => n).join('+') : ''}${BigInt(o.deny) ? ' -' + [...Object.entries(P)].filter(([, b]) => BigInt(o.deny) & b).map(([n]) => n).join('-') : ''}`;

function imprimirPlan(plan, nombresRol) {
    console.log(`\n=== SE CONSERVAN (${plan.conservar.length}) ===`);
    plan.conservar.forEach((c) => console.log(`  ${etiqueta(c).padEnd(9)} ${c.id}  ${c.name}`));
    const cats = plan.borrar.filter((c) => c.type === CATEGORIA), canales = plan.borrar.filter((c) => c.type !== CATEGORIA);
    console.log(`\n=== SE BORRAN: ${canales.length} canales y ${cats.length} categorías ===`);
    canales.forEach((c) => console.log(`  🗑️ ${etiqueta(c).padEnd(9)} ${c.id}  ${c.name}`));
    cats.forEach((c) => console.log(`  🗑️ ${etiqueta(c).padEnd(9)} ${c.id}  ${c.name}`));
    console.log(`\n=== SE CREAN: ${plan.crear.length} categorías y ${plan.crear.reduce((n, c) => n + c.canales.length, 0)} canales ===`);
    for (const cat of plan.crear) {
        console.log(`\n  ➕ ${cat.nombre}  [${cat.acceso === 'staff' ? 'SOLO STAFF' : '@everyone ve, no escribe'}]`);
        console.log(`       permisos categoría: ${cat.permisos.map((o) => nombrePerm(o, nombresRol)).join(' | ')}`);
        for (const c of cat.canales) console.log(`     ${c.tipo === VOZ ? '🔊' : '#'} ${c.nombre}${cat.acceso === 'publico' ? (c.escribe ? '   (@everyone puede escribir)' : '   (solo lectura)') : ''}`);
    }
}

async function main() {
    const ejecutar = process.argv.includes('--ejecutar');
    const soloVerificar = process.argv.includes('--verificar');
    process.loadEnvFile(path.join(__dirname, '..', '.env'));
    const { DISCORD_TOKEN: token, DISCORD_GUILD_ID: guildId } = process.env;
    const protegidos = new Set(lista(process.env.PROTEGIDOS_IDS));
    const staffIds = lista(process.env.ADMIN_ROLE_IDS);
    if (!token || !guildId || !staffIds.length) throw new Error('Faltan DISCORD_TOKEN, DISCORD_GUILD_ID o ADMIN_ROLE_IDS en .env');
    const api = cliente(token);
    const auditoria = crearAuditoria();

    const roles = await api('GET', `/guilds/${guildId}/roles`);
    const nombresRol = new Map(roles.map((r) => [r.id, r.name]));
    const faltan = staffIds.filter((id) => !nombresRol.has(id));
    if (faltan.length) throw new Error(`ADMIN_ROLE_IDS tiene ${faltan.length} id(s) que no son roles de este servidor`);
    const actual = await api('GET', `/guilds/${guildId}/channels`);
    const plan = planear(actual, { protegidos, everyoneId: guildId, staffIds });

    if (soloVerificar) return verificar(actual, roles, roles, plan, { api, guildId });

    imprimirPlan(plan, nombresRol);
    const est = actual.find((c) => c.id === ESTADISTICAS_ID);
    console.log(`\n  🔧 ${est ? `Se ajusta @everyone en "${est.name}": ver sí, escribir no (se conservan los demás permisos)` : 'ATENCIÓN: no se encontró la categoría de estadísticas'}`);
    console.log(`\nRoles: ${roles.length} (solo lectura, no se modifican). Staff con acceso: ${staffIds.map((i) => nombresRol.get(i)).join(', ')}`);

    if (!ejecutar) {
        auditoria.registrar({ evento: 'reconstruir_dry_run', borrar: plan.borrar.length, crear: plan.crear.reduce((n, c) => n + 1 + c.canales.length, 0) });
        console.log('\n🧪 DRY-RUN: no se cambió nada. Para ejecutar: node scripts/reconstruir.js --ejecutar');
        return;
    }

    const resultados = [];
    const paso = async (tipo, nombre, fn) => {
        try { const r = await fn(); resultados.push({ tipo, nombre, ok: true }); console.log(`  ✓ ${tipo} ${nombre}`); return r; }
        catch (e) { resultados.push({ tipo, nombre, ok: false, error: e.message }); console.log(`  ✗ ${tipo} ${nombre}: ${e.message}`); return null; }
    };
    console.log('\nEjecutando…');
    for (const c of plan.borrar.filter((x) => x.type !== CATEGORIA)) await paso('borrar_canal', c.name, () => api('DELETE', `/channels/${c.id}`));
    for (const c of plan.borrar.filter((x) => x.type === CATEGORIA)) await paso('borrar_categoria', c.name, () => api('DELETE', `/channels/${c.id}`));
    if (est) {
        const otros = (est.permission_overwrites || []).filter((o) => o.id !== guildId);
        await paso('permisos_estadisticas', est.name, () => api('PATCH', `/channels/${est.id}`, { permission_overwrites: [...otros, ow(guildId, P.VER | P.HISTORIAL, SIN_ESCRIBIR)] }));
    }
    for (const cat of plan.crear) {
        const creada = await paso('crear_categoria', cat.nombre, () => api('POST', `/guilds/${guildId}/channels`, { name: cat.nombre, type: CATEGORIA, permission_overwrites: cat.permisos }));
        if (!creada) { console.log(`  ↪ se omiten los canales de ${cat.nombre}`); continue; }
        for (const c of cat.canales) await paso('crear_canal', `${cat.nombre}/${c.nombre}`, () => api('POST', `/guilds/${guildId}/channels`, { name: c.nombre, type: c.tipo, parent_id: creada.id, permission_overwrites: c.permisos }));
    }
    const fallas = resultados.filter((r) => !r.ok);
    auditoria.registrar({ evento: 'reconstruir', usuarioScript: 'cli', ok: resultados.length - fallas.length, fallas: fallas.length, acciones: resultados });
    console.log(`\nResultado: ${resultados.length - fallas.length}/${resultados.length} acciones OK. Registro en data/auditoria.jsonl`);
    await verificar(await api('GET', `/guilds/${guildId}/channels`), roles, await api('GET', `/guilds/${guildId}/roles`), plan, { api, guildId });
}

/** Compara el servidor con la estructura esperada + los canales conservados, y los roles antes/después. */
async function verificar(canales, rolesAntes, rolesAhora, plan) {
    const esperadas = new Set(plan.crear.map((c) => c.nombre.toLowerCase()));
    const cats = canales.filter((c) => c.type === CATEGORIA);
    const protegidos = new Set(plan.conservar.map((c) => c.id));
    const sobran = canales.filter((c) => !protegidos.has(c.id) && c.type === CATEGORIA && !esperadas.has(c.name.toLowerCase()));
    const sueltos = canales.filter((c) => !protegidos.has(c.id) && c.type !== CATEGORIA && !c.parent_id);
    let ok = true;
    const chequeo = (cond, texto) => { if (!cond) ok = false; console.log(`  ${cond ? '✓' : '✗'} ${texto}`); };
    console.log('\n=== VERIFICACIÓN ===');
    for (const cat of plan.crear) {
        const real = cats.find((c) => c.name.toLowerCase() === cat.nombre.toLowerCase());
        const hijos = real ? canales.filter((c) => c.parent_id === real.id).map((c) => c.name.toLowerCase()) : [];
        const faltan = cat.canales.filter((c) => !hijos.includes(c.nombre.toLowerCase())).map((c) => c.nombre);
        chequeo(real && !faltan.length && hijos.length === cat.canales.length, `${cat.nombre}: ${hijos.length}/${cat.canales.length} canales${faltan.length ? ` (faltan: ${faltan.join(', ')})` : ''}`);
    }
    chequeo(plan.conservar.every((c) => canales.some((x) => x.id === c.id)), `se conservan ${plan.conservar.length} elementos protegidos (estadísticas)`);
    chequeo(!sobran.length && !sueltos.length, 'no sobra ninguna categoría ni canal fuera de la estructura nueva');
    const idsAntes = new Set(rolesAntes.map((r) => r.id)), idsAhora = new Set(rolesAhora.map((r) => r.id));
    chequeo(idsAntes.size === idsAhora.size && [...idsAntes].every((i) => idsAhora.has(i)), `roles intactos (${idsAhora.size})`);
    console.log(ok ? '\nTodo coincide.' : '\n⚠️ Hay diferencias.');
}

if (require.main === module) main().catch((e) => { console.error('Error:', e.message); process.exit(1); });

module.exports = { planear, permisos, ESTRUCTURA, P, SIN_ESCRIBIR, ESTADISTICAS_ID };
