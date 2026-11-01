'use strict';

/**
 * Validador estricto del plan que devuelve Groq. Nada de la salida del modelo se usa sin pasar por acá:
 * claves desconocidas, tipos raros, borrados sin marca explícita o ids protegidos => se rechaza todo el plan.
 */

const SNOWFLAKE = /^\d{17,20}$/;
const COLOR = /^#[0-9a-fA-F]{6}$/;
const TIPOS_CANAL = ['texto', 'voz', 'anuncios'];
// Permisos de rol permitidos. Fuera de la lista (Administrator, ManageGuild, ManageRoles, BanMembers…) nunca se otorgan.
const PERMISOS_PERMITIDOS = [
    'ViewChannel', 'SendMessages', 'ReadMessageHistory', 'AddReactions', 'AttachFiles', 'EmbedLinks',
    'UseApplicationCommands', 'Connect', 'Speak', 'CreatePublicThreads', 'SendMessagesInThreads',
    'ManageMessages', 'MuteMembers', 'ModerateMembers',
];
const LIMITES = { roles: 50, categorias: 20, canalesPorCategoria: 50 };

const CLAVES_ROL = ['nombre', 'color', 'permisos', 'mostrar_aparte', 'id', 'borrar'];
const CLAVES_CATEGORIA = ['nombre', 'canales', 'id', 'borrar'];
const CLAVES_CANAL = ['nombre', 'tipo', 'tema', 'roles_ver', 'solo_lectura', 'id', 'borrar'];
const CLAVES_PLAN = ['resumen', 'roles', 'categorias'];

const esObjeto = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const esTexto = (v, min, max) => typeof v === 'string' && v.trim().length >= min && v.length <= max;
const norm = (s) => s.trim().toLowerCase();

function soloClaves(obj, permitidas, ruta, errores) {
    for (const k of Object.keys(obj)) if (!permitidas.includes(k)) errores.push(`${ruta}: clave no permitida "${k}"`);
}

/** "borrar" solo vale si es exactamente el booleano true. Cualquier otro valor distinto de false/ausente se rechaza. */
function validarBorrar(item, ruta, protegidos, errores) {
    if ('borrar' in item && typeof item.borrar !== 'boolean') errores.push(`${ruta}: "borrar" debe ser true o false (booleano)`);
    if ('id' in item && !(typeof item.id === 'string' && SNOWFLAKE.test(item.id))) errores.push(`${ruta}: "id" inválido`);
    if (typeof item.id === 'string' && protegidos.has(item.id)) errores.push(`${ruta}: el id ${item.id} está protegido y no se puede tocar`);
    if (item.borrar === true && !(typeof item.id === 'string' && SNOWFLAKE.test(item.id))) errores.push(`${ruta}: para borrar hay que indicar el "id" del elemento existente`);
}

function validarRol(r, i, protegidos, errores) {
    const ruta = `roles[${i}]`;
    if (!esObjeto(r)) return errores.push(`${ruta}: debe ser un objeto`);
    soloClaves(r, CLAVES_ROL, ruta, errores);
    if (!esTexto(r.nombre, 1, 100)) errores.push(`${ruta}: "nombre" obligatorio (1-100 caracteres)`);
    else if (norm(r.nombre) === '@everyone' || norm(r.nombre) === 'everyone') errores.push(`${ruta}: no se puede usar @everyone`);
    if ('color' in r && !(typeof r.color === 'string' && COLOR.test(r.color))) errores.push(`${ruta}: "color" debe ser #RRGGBB`);
    if ('mostrar_aparte' in r && typeof r.mostrar_aparte !== 'boolean') errores.push(`${ruta}: "mostrar_aparte" debe ser booleano`);
    if ('permisos' in r) {
        if (!Array.isArray(r.permisos) || r.permisos.length > 30) errores.push(`${ruta}: "permisos" debe ser una lista (máx. 30)`);
        else for (const p of r.permisos) if (!PERMISOS_PERMITIDOS.includes(p)) errores.push(`${ruta}: permiso no permitido "${String(p).slice(0, 40)}"`);
    }
    validarBorrar(r, ruta, protegidos, errores);
}

function validarCanal(c, ruta, protegidos, errores) {
    if (!esObjeto(c)) return errores.push(`${ruta}: debe ser un objeto`);
    soloClaves(c, CLAVES_CANAL, ruta, errores);
    if (!esTexto(c.nombre, 1, 100)) errores.push(`${ruta}: "nombre" obligatorio (1-100 caracteres)`);
    if (!TIPOS_CANAL.includes(c.tipo)) errores.push(`${ruta}: "tipo" debe ser ${TIPOS_CANAL.join(', ')}`);
    if ('tema' in c && !esTexto(c.tema, 0, 1024)) errores.push(`${ruta}: "tema" inválido (máx. 1024)`);
    if ('solo_lectura' in c && typeof c.solo_lectura !== 'boolean') errores.push(`${ruta}: "solo_lectura" debe ser booleano`);
    if ('roles_ver' in c) {
        if (!Array.isArray(c.roles_ver) || c.roles_ver.length > 25 || !c.roles_ver.every((n) => esTexto(n, 1, 100))) errores.push(`${ruta}: "roles_ver" debe ser una lista de nombres de rol (máx. 25)`);
    }
    validarBorrar(c, ruta, protegidos, errores);
}

function validarCategoria(cat, i, protegidos, errores) {
    const ruta = `categorias[${i}]`;
    if (!esObjeto(cat)) return errores.push(`${ruta}: debe ser un objeto`);
    soloClaves(cat, CLAVES_CATEGORIA, ruta, errores);
    if (!esTexto(cat.nombre, 1, 100)) errores.push(`${ruta}: "nombre" obligatorio (1-100 caracteres)`);
    validarBorrar(cat, ruta, protegidos, errores);
    if (!Array.isArray(cat.canales)) return errores.push(`${ruta}: "canales" debe ser una lista`);
    if (cat.canales.length > LIMITES.canalesPorCategoria) errores.push(`${ruta}: máximo ${LIMITES.canalesPorCategoria} canales`);
    cat.canales.forEach((c, j) => validarCanal(c, `${ruta}.canales[${j}]`, protegidos, errores));
    // Borrar una categoría arrastra la decisión sobre sus canales: no se borra nada que no esté marcado uno por uno.
}

function duplicados(nombres, ruta, errores) {
    const vistos = new Set();
    for (const n of nombres) {
        if (typeof n !== 'string') continue;
        const k = norm(n);
        if (vistos.has(k)) errores.push(`${ruta}: nombre repetido "${n.slice(0, 40)}"`);
        vistos.add(k);
    }
}

/**
 * validarPlan(entrada, { protegidos: Set|Array }) -> { ok: true, plan } | { ok: false, errores: string[] }
 * `entrada` puede ser el texto JSON crudo o un objeto ya parseado.
 */
function validarPlan(entrada, { protegidos = [] } = {}) {
    const prot = protegidos instanceof Set ? protegidos : new Set(protegidos);
    let data = entrada;
    if (typeof entrada === 'string') {
        if (entrada.length > 100_000) return { ok: false, errores: ['La respuesta es demasiado grande.'] };
        try { data = JSON.parse(entrada); } catch { return { ok: false, errores: ['La respuesta no es JSON válido.'] }; }
    }
    if (!esObjeto(data)) return { ok: false, errores: ['El plan debe ser un objeto JSON.'] };

    const errores = [];
    soloClaves(data, CLAVES_PLAN, 'plan', errores);
    if ('resumen' in data && !esTexto(data.resumen, 0, 500)) errores.push('plan: "resumen" inválido (máx. 500)');
    if (!Array.isArray(data.roles)) errores.push('plan: "roles" debe ser una lista');
    if (!Array.isArray(data.categorias)) errores.push('plan: "categorias" debe ser una lista');
    if (errores.length) return { ok: false, errores };

    if (data.roles.length > LIMITES.roles) errores.push(`plan: máximo ${LIMITES.roles} roles`);
    if (data.categorias.length > LIMITES.categorias) errores.push(`plan: máximo ${LIMITES.categorias} categorías`);
    if (!data.roles.length && !data.categorias.length) errores.push('plan: está vacío');
    data.roles.forEach((r, i) => validarRol(r, i, prot, errores));
    data.categorias.forEach((c, i) => validarCategoria(c, i, prot, errores));
    duplicados(data.roles.map((r) => r?.nombre), 'roles', errores);
    duplicados(data.categorias.map((c) => c?.nombre), 'categorias', errores);
    data.categorias.forEach((c, i) => Array.isArray(c?.canales) && duplicados(c.canales.map((x) => x?.nombre), `categorias[${i}].canales`, errores));

    if (errores.length) return { ok: false, errores: errores.slice(0, 25) };
    return { ok: true, plan: data };
}

module.exports = { validarPlan, PERMISOS_PERMITIDOS, TIPOS_CANAL, LIMITES, SNOWFLAKE };
