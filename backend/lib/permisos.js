'use strict';
// Permisos del acceso compartido. Funciones puras: se testean con `node --test backend/test`.
// Espejo de core/app/Models/PermisosServidor.php (Laravel aplica la misma matriz antes de reenviar; acá se vuelve a aplicar
// y además protege la consola en vivo, que no pasa por Laravel). Un invitado solo hace lo que la matriz permite: lo demás es 403.

const GRUPOS = {
    Control: ['iniciar', 'detener', 'consola', 'registro', 'jugadores'],
    Opciones: ['opciones', 'tunel', 'reinstalar', 'duplicar', 'compartir'],
    Archivos: ['archivos', 'mundos', 'plugins', 'respaldos', 'software'],
};
/** Nunca se delegan: administrar el acceso, duplicar y reinstalar son del dueño. */
const SOLO_DUENO = ['compartir', 'duplicar', 'reinstalar'];
const DELEGABLES = ['iniciar', 'detener', 'consola', 'registro', 'jugadores', 'opciones', 'tunel', 'archivos', 'mundos', 'plugins', 'respaldos', 'software'];
const PERMISOS_ARCHIVOS = ['archivos', 'mundos', 'plugins', 'respaldos', 'software'];

/** Método + ruta → permiso exigido a un invitado. '' = alcanza con ser invitado. Lo que no figura se rechaza. */
const RUTAS = {
    'GET api/server/status': '',
    'GET api/server/stats': '',
    'GET api/project/deploy-status': '',
    'POST api/server/start': 'iniciar',
    'POST api/server/stop': 'detener',
    'POST api/server/restart': 'detener',
    'POST api/server/command': 'consola',
    'POST api/server/mine-ai': 'registro',
    'GET api/server/players': 'jugadores',
    'GET api/server/settings': 'opciones',
    'POST api/server/settings': 'opciones', // cambiar la versión además exige "software" (ver cambiaSoftware)
    'GET api/server/network': 'tunel',
    'POST api/server/network/reset': 'tunel',
    'GET api/server/playitlogs': 'tunel',
    'POST api/project/ip': 'tunel',
};

/** "/API/Server//start/?x=1" → "api/server/start". Express no distingue mayúsculas ni barras finales: la matriz tampoco. */
function normalizarRuta(url) {
    return String(url ?? '').split('?')[0].toLowerCase().replace(/\/{2,}/g, '/').replace(/^\/|\/$/g, '');
}

/**
 * Categoría de una ruta del gestor de archivos → permiso. Por el primer tramo, sin distinguir mayúsculas:
 * mundos (world*, worlds), plugins (plugins, mods), respaldos (backups, respaldos), software (jar/scripts en la raíz, libraries,
 * versions, cache) y archivos (el resto). La raíz acepta cualquiera de los cinco permisos de archivos ('*archivos').
 */
function permisosDeArchivo(ruta) {
    const partes = String(ruta ?? '').replace(/\\/g, '/').trim().split('/').filter(p => p && p !== '.');
    if (!partes.length) return ['*archivos'];
    const primero = partes[0].toLowerCase();
    if (/^worlds?($|[_-])/.test(primero)) return ['mundos'];
    if (['plugins', 'mods'].includes(primero)) return ['plugins'];
    if (['backups', 'backup', 'respaldos'].includes(primero)) return ['respaldos'];
    if (['libraries', 'versions', 'cache', 'bedrock_server'].includes(primero)) return ['software'];
    if (partes.length === 1 && /\.(jar|sh|bat)$/.test(primero)) return ['software'];
    return ['archivos'];
}

/** ¿Alcanzan los permisos concedidos? '*archivos' se cumple con cualquiera de los cinco de archivos. */
function alcanza(exigidos, concedidos) {
    const tiene = new Set(concedidos || []);
    return exigidos.every(c => (c === '*archivos' ? PERMISOS_ARCHIVOS.some(p => tiene.has(p)) : tiene.has(c)));
}

/** Permisos que exige una ruta que NO es del gestor de archivos; null = un invitado no puede (solo el dueño, o ruta desconocida). */
function requeridos(metodo, ruta) {
    const c = RUTAS[`${String(metodo).toUpperCase()} ${normalizarRuta(ruta)}`];
    return c === undefined ? null : c === '' ? [] : [c];
}

/** Cambiar la versión (o el software) además exige "software". `versionActual` sale del contenedor, no del pedido. */
function cambiaSoftware(cambios, versionActual) {
    return cambios?.VERSION !== undefined && String(cambios.VERSION) !== String(versionActual || 'LATEST');
}

/**
 * Lee la cabecera x-accesos que firma Laravel: base64 de {servidorId: {p: [permisos], o: usuarioDelDueño}}.
 * Falla cerrado: cualquier cosa rara devuelve un mapa vacío. Solo se conservan permisos delegables.
 * @returns {Map<string, {permisos: string[], owner: string|null}>}
 */
function decodificarAccesos(valor) {
    const mapa = new Map();
    if (typeof valor !== 'string' || !valor || valor.length > 65536) return mapa;
    try {
        const crudo = JSON.parse(Buffer.from(valor, 'base64').toString('utf8'));
        if (!crudo || typeof crudo !== 'object' || Array.isArray(crudo)) return mapa;
        for (const [id, v] of Object.entries(crudo).slice(0, 200)) {
            if (!/^[a-z0-9-]{1,64}$/.test(id) || !v || !Array.isArray(v.p)) continue;
            mapa.set(id, { permisos: DELEGABLES.filter(k => v.p.includes(k)), owner: typeof v.o === 'string' ? v.o.slice(0, 64) : null });
        }
    } catch { /* cabecera inválida: nadie es invitado */ }
    return mapa;
}

module.exports = { GRUPOS, SOLO_DUENO, DELEGABLES, PERMISOS_ARCHIVOS, RUTAS, normalizarRuta, permisosDeArchivo, alcanza, requeridos, cambiaSoftware, decodificarAccesos };
