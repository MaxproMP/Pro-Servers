'use strict';
const { SNOWFLAKE } = require('./plan');

// Tipos de canal de Discord (ChannelType): se usan los números para que esta librería no dependa de discord.js.
const TIPO_CANAL = { texto: 0, voz: 2, anuncios: 5 };
const TIPO_CATEGORIA = 4;

const norm = (s) => String(s).trim().toLowerCase();

/**
 * Convierte el plan en una lista de acciones comparándolo con el estado real del servidor.
 * - Crea solo lo que falta (por nombre): nunca modifica ni reemplaza lo que ya existe.
 * - Borra ÚNICAMENTE elementos con "borrar": true, con id que exista y nombre idéntico, y que no estén protegidos.
 *
 * snapshot = { roles: [{id, name, managed}], categorias: [{id, name, hijos: n}], canales: [{id, name, parentId}] }
 * -> { acciones: [...], omitidos: [string] }
 */
function construirCambios(plan, snapshot, protegidos = new Set()) {
    const prot = protegidos instanceof Set ? protegidos : new Set(protegidos);
    const acciones = [];
    const omitidos = [];
    const rolesExistentes = new Map(snapshot.roles.map((r) => [norm(r.name), r]));
    const catExistentes = new Map(snapshot.categorias.map((c) => [norm(c.name), c]));

    for (const r of plan.roles) {
        if (r.borrar === true) {
            const real = snapshot.roles.find((x) => x.id === r.id);
            if (!real) omitidos.push(`rol ${r.nombre}: el id no existe en el servidor`);
            else if (prot.has(real.id)) omitidos.push(`rol ${r.nombre}: protegido`);
            else if (real.managed || real.name === '@everyone') omitidos.push(`rol ${r.nombre}: es un rol del sistema`);
            else if (real.name !== r.nombre) omitidos.push(`rol ${r.nombre}: el nombre no coincide con el del servidor`);
            else acciones.push({ tipo: 'borrar_rol', id: real.id, nombre: real.name });
            continue;
        }
        const ya = rolesExistentes.get(norm(r.nombre));
        if (ya) { omitidos.push(`rol ${r.nombre}: ya existe, no se modifica`); continue; }
        acciones.push({ tipo: 'crear_rol', nombre: r.nombre, color: r.color, permisos: r.permisos || [], mostrarAparte: r.mostrar_aparte === true });
    }

    for (const cat of plan.categorias) {
        if (cat.borrar === true) {
            const real = snapshot.categorias.find((x) => x.id === cat.id);
            const hijosMarcados = cat.canales.filter((c) => c.borrar === true).length;
            if (!real) omitidos.push(`categoría ${cat.nombre}: el id no existe en el servidor`);
            else if (prot.has(real.id)) omitidos.push(`categoría ${cat.nombre}: protegida`);
            else if (real.name !== cat.nombre) omitidos.push(`categoría ${cat.nombre}: el nombre no coincide con el del servidor`);
            else if (real.hijos > hijosMarcados) omitidos.push(`categoría ${cat.nombre}: tiene canales que no están marcados para borrar`);
            else acciones.push({ tipo: 'borrar_categoria', id: real.id, nombre: real.name });
        }
        const existente = catExistentes.get(norm(cat.nombre));
        const crear = cat.borrar !== true && !existente;
        if (crear) acciones.push({ tipo: 'crear_categoria', nombre: cat.nombre });
        else if (cat.borrar !== true) omitidos.push(`categoría ${cat.nombre}: ya existe, no se modifica`);

        for (const c of cat.canales) {
            if (c.borrar === true) {
                const real = snapshot.canales.find((x) => x.id === c.id);
                if (!real) omitidos.push(`canal ${c.nombre}: el id no existe en el servidor`);
                else if (prot.has(real.id) || (real.parentId && prot.has(real.parentId))) omitidos.push(`canal ${c.nombre}: protegido`);
                else if (real.name !== c.nombre) omitidos.push(`canal ${c.nombre}: el nombre no coincide con el del servidor`);
                else acciones.push({ tipo: 'borrar_canal', id: real.id, nombre: real.name });
                continue;
            }
            if (cat.borrar === true) { omitidos.push(`canal ${c.nombre}: su categoría se borra, no se crea`); continue; }
            const yaEnCat = existente && snapshot.canales.some((x) => x.parentId === existente.id && norm(x.name) === norm(c.nombre));
            if (yaEnCat) { omitidos.push(`canal ${c.nombre}: ya existe en ${cat.nombre}, no se modifica`); continue; }
            acciones.push({
                tipo: 'crear_canal', categoria: cat.nombre, categoriaId: existente?.id, nombre: c.nombre, canal: c.tipo,
                tema: c.tema, rolesVer: c.roles_ver || [], soloLectura: c.solo_lectura === true,
            });
        }
    }
    return { acciones, omitidos };
}

const TITULOS = {
    crear_rol: (a) => `➕ Crear rol "${a.nombre}"`,
    crear_categoria: (a) => `➕ Crear categoría "${a.nombre}"`,
    crear_canal: (a) => `➕ Crear canal ${a.canal} "${a.nombre}" en "${a.categoria}"`,
    borrar_rol: (a) => `🗑️ BORRAR rol "${a.nombre}"`,
    borrar_categoria: (a) => `🗑️ BORRAR categoría "${a.nombre}"`,
    borrar_canal: (a) => `🗑️ BORRAR canal "${a.nombre}"`,
};

/** Resumen legible (máx. `max` caracteres, para entrar en un mensaje de Discord). */
function resumir({ acciones, omitidos }, max = 1800) {
    const cuenta = (t) => acciones.filter((a) => a.tipo === t).length;
    const cab = `**${acciones.length} cambios** — crear: ${cuenta('crear_rol')} roles, ${cuenta('crear_categoria')} categorías, ${cuenta('crear_canal')} canales · borrar: ${cuenta('borrar_rol') + cuenta('borrar_categoria') + cuenta('borrar_canal')}`;
    let out = cab + '\n' + acciones.map((a) => TITULOS[a.tipo](a)).join('\n');
    if (omitidos.length) out += `\n\nOmitidos (${omitidos.length}):\n` + omitidos.map((o) => `• ${o}`).join('\n');
    return out.length > max ? out.slice(0, max - 40) + '\n… (resumen recortado)' : out;
}

/** Foto del servidor con discord.js, reducida a lo que usa construirCambios. */
async function tomarSnapshot(guild) {
    await Promise.all([guild.roles.fetch(), guild.channels.fetch()]);
    const canales = [...guild.channels.cache.values()];
    return {
        roles: [...guild.roles.cache.values()].map((r) => ({ id: r.id, name: r.name, managed: r.managed })),
        categorias: canales.filter((c) => c.type === TIPO_CATEGORIA).map((c) => ({ id: c.id, name: c.name, hijos: canales.filter((x) => x.parentId === c.id).length })),
        canales: canales.filter((c) => c.type !== TIPO_CATEGORIA).map((c) => ({ id: c.id, name: c.name, parentId: c.parentId })),
    };
}

/**
 * Ejecuta las acciones, en orden (roles → categorías → canales → borrados). Cada acción falla por separado.
 * -> [{ accion, ok, error? }]
 */
async function ejecutar(guild, acciones) {
    const resultados = [];
    const rolPorNombre = (n) => guild.roles.cache.find((r) => norm(r.name) === norm(n));
    const catPorNombre = (n) => guild.channels.cache.find((c) => c.type === TIPO_CATEGORIA && norm(c.name) === norm(n));
    const orden = ['crear_rol', 'crear_categoria', 'crear_canal', 'borrar_canal', 'borrar_categoria', 'borrar_rol'];
    const ordenadas = [...acciones].sort((a, b) => orden.indexOf(a.tipo) - orden.indexOf(b.tipo));

    for (const a of ordenadas) {
        try {
            if (a.tipo === 'crear_rol') {
                await guild.roles.create({ name: a.nombre, color: a.color, permissions: a.permisos, hoist: a.mostrarAparte, reason: 'proservers-architect' });
            } else if (a.tipo === 'crear_categoria') {
                await guild.channels.create({ name: a.nombre, type: TIPO_CATEGORIA, reason: 'proservers-architect' });
            } else if (a.tipo === 'crear_canal') {
                const permisos = [];
                if (a.rolesVer.length) {
                    permisos.push({ id: guild.roles.everyone.id, deny: ['ViewChannel'] });
                    for (const n of a.rolesVer) { const r = rolPorNombre(n); if (r) permisos.push({ id: r.id, allow: ['ViewChannel'] }); }
                }
                if (a.soloLectura) permisos.push({ id: guild.roles.everyone.id, deny: ['SendMessages'] });
                await guild.channels.create({
                    name: a.nombre, type: TIPO_CANAL[a.canal], topic: a.canal === 'voz' ? undefined : a.tema,
                    parent: a.categoriaId || catPorNombre(a.categoria)?.id, permissionOverwrites: permisos, reason: 'proservers-architect',
                });
            } else if (a.tipo === 'borrar_canal' || a.tipo === 'borrar_categoria') {
                if (!SNOWFLAKE.test(a.id)) throw new Error('id inválido');
                await (await guild.channels.fetch(a.id)).delete('proservers-architect');
            } else if (a.tipo === 'borrar_rol') {
                await (await guild.roles.fetch(a.id)).delete('proservers-architect');
            }
            resultados.push({ accion: a, ok: true });
        } catch (e) {
            resultados.push({ accion: a, ok: false, error: String(e?.message || e).slice(0, 200) });
        }
    }
    return resultados;
}

module.exports = { construirCambios, resumir, tomarSnapshot, ejecutar, TIPO_CANAL };
