'use strict';

// Entorno del contenedor y validación del pedido de deploy.
//
// Server Pack (TYPE=AUTO_CURSEFORGE) está DESHABILITADO para el lanzamiento: la imagen itzg descarga el modpack
// dentro del contenedor del cliente y para eso necesita CF_API_KEY en su entorno, donde el código del cliente
// (plugins, mods) la puede leer. Se reactiva con SERVER_PACK_HABILITADO=true cuando la instalación se haga sin
// exponer la key. La búsqueda y descarga de mods individuales (/api/curseforge/*) siguen en el backend.

const SERVER_PACK_NO_DISPONIBLE = 'Server Pack (modpacks de CurseForge) no está disponible por ahora. Podés usar un modpack de Modrinth o instalar mods individuales.';

function serverPackHabilitado() {
    return String(process.env.SERVER_PACK_HABILITADO || '').trim().toLowerCase() === 'true';
}

function getServerEnv(payload, port, limites) {
    const env = [
        'EULA=TRUE',
        `MOTD=${payload.motd || 'Professional Server'}`,
        // Puerto INTERNO del contenedor: Docker publica 25565/tcp (o 19132/udp) en el puerto asignado del host.
        // Usar el puerto del host acá dejaba sin conexión a todo servidor que no fuera el primero (25565).
        `SERVER_PORT=${payload.edition === 'bedrock' ? 19132 : 25565}`,
        `MAX_PLAYERS=${limites.maxPlayers}`,
    ];

    if (payload.edition === 'bedrock') {
        env.push(`SERVER_NAME=${payload.projectName || 'ProServer'}`);
        env.push(`VERSION=${payload.version === 'PREVIEW' ? 'PREVIEW' : 'LATEST'}`);
    } else {
        // Java
        const typeMap = {
            'vanilla': 'VANILLA',
            'paper': 'PAPER',
            'spigot': 'SPIGOT',
            'forge': 'FORGE',
            'fabric': 'FABRIC',
            'purpur': 'PURPUR',
            'Server Pack': 'AUTO_CURSEFORGE',
            'modrinth': 'MODRINTH',
        };
        env.push(`TYPE=${typeMap[payload.software] || 'VANILLA'}`);

        // En modpacks la versión de Minecraft la fija el propio pack.
        if (payload.version && payload.version !== 'LATEST' && !['Server Pack', 'modrinth'].includes(payload.software)) {
            env.push(`VERSION=${payload.version}`);
        }

        if (payload.software === 'Server Pack') {
            env.push(`CF_SLUG=${payload.cfSlug}`);
            if (payload.curseforgeFileId) env.push(`CF_FILE_ID=${payload.curseforgeFileId}`);
            // La key de la plataforma solo viaja si Server Pack está habilitado (lo está solo con el flag, ver arriba).
            if (serverPackHabilitado()) env.push(`CF_API_KEY=${(process.env.CURSEFORGE_API_KEY || '').replace(/^"|"$/g, '').trim()}`);
        }

        if (payload.software === 'modrinth') {
            env.push(`MODRINTH_MODPACK=${payload.modrinthSlug}`);
            if (payload.modrinthVersion) env.push(`MODRINTH_VERSION=${payload.modrinthVersion}`);
        }

        if (payload.modpackUrl) {
            env.push(`GENERIC_PACK=${payload.modpackUrl}`);
        }

        // Xms bajo: la JVM no reserva todo el heap al arrancar (varios servidores comparten el host).
        env.push(`INIT_MEMORY=${Math.min(1024, limites.heapMb)}M`);
        env.push(`MAX_MEMORY=${limites.heapMb}M`);
        // Servidores nuevos: solo cuentas premium de Minecraft (online-mode=true). Los existentes no se tocan: su entorno se
        // conserva al recrear el contenedor (lib/contenedor.js).
        env.push('ONLINE_MODE=TRUE');
    }

    return env;
}

// === HELPER: Validación del pedido de deploy (listas permitidas) ===
const SOFTWARE_POR_EDICION = {
    java: ['vanilla', 'paper', 'purpur', 'spigot', 'forge', 'fabric', 'Server Pack', 'modrinth'],
    bedrock: ['bedrock'],
};
const SLUG_RE = /^[a-z0-9][a-z0-9_.-]{0,99}$/i;

function validarPedidoDeploy(body) {
    const { edition, software, version } = body;
    if (!SOFTWARE_POR_EDICION[edition]) return 'Edición inválida.';
    if (!SOFTWARE_POR_EDICION[edition].includes(software)) return 'Motor no soportado para esta edición.';
    if (software === 'Server Pack' && !serverPackHabilitado()) return SERVER_PACK_NO_DISPONIBLE;
    const versionOk = edition === 'bedrock'
        ? ['LATEST', 'PREVIEW'].includes(version)
        : version === 'LATEST' || /^\d+\.\d+(\.\d+)?$/.test(version || '');
    if (!versionOk) return 'Versión inválida.';
    if (typeof body.projectName !== 'string' || !/^[\p{L}\p{N} _.-]{3,32}$/u.test(body.projectName.trim())) {
        return 'El nombre debe tener entre 3 y 32 caracteres (letras, números, espacios, _ . -).';
    }
    if (body.motd != null && (typeof body.motd !== 'string' || body.motd.length > 59 || /[\r\n]/.test(body.motd))) {
        return 'El MOTD admite hasta 59 caracteres en una sola línea.';
    }
    if (software === 'Server Pack') {
        if (!SLUG_RE.test(body.cfSlug || '')) return 'Modpack de CurseForge inválido.';
        if (body.curseforgeFileId != null && !/^\d{1,12}$/.test(String(body.curseforgeFileId))) return 'Archivo de CurseForge inválido.';
    }
    if (software === 'modrinth') {
        if (!SLUG_RE.test(body.modrinthSlug || '')) return 'Modpack de Modrinth inválido.';
        if (body.modrinthVersion != null && !/^[a-zA-Z0-9]{8}$/.test(body.modrinthVersion)) return 'Versión de Modrinth inválida.';
    }
    return null;
}

/**
 * Zona de Hielo por servidor. Marca `frozen` (y por qué, en `frozenMotivo`) sobre los registros de projects.json y
 * devuelve los servidores cuyos contenedores hay que detener (freeze) o arrancar (descongelar).
 * - motivo 'reembolso': idempotente y acotado. Congelar deja todos los servidores con motivo 'reembolso' (también los
 *   que ya estaban congelados por otra causa); descongelar solo libera los que tienen ese motivo.
 * - sin motivo (staff y vencimiento): congela o descongela todo, con dos excepciones para no perder un reembolso:
 *   congelar encima de un congelado por reembolso conserva ese motivo, y con `conservarReembolso` el descongelado
 *   deja congelados los de motivo 'reembolso' (Laravel lo pide mientras la cuenta tenga un reembolso sin plan vigente).
 */
function aplicarCongelado(servers, freeze, motivo = null, { conservarReembolso = false, ahora = new Date() } = {}) {
    const tocar = [];
    // Día de congelado (Zona de Hielo): cuenta la retención de los archivos. Se fija al congelar y se borra al descongelar.
    const congelar = (s) => { if (!s.frozen || !s.frozenAt) s.frozenAt = ahora.toISOString(); s.frozen = true; };
    const descongelar = (s) => { s.frozen = false; delete s.frozenMotivo; delete s.frozenAt; delete s.hieloAvisos; };
    for (const s of servers) {
        const porReembolso = s.frozen && s.frozenMotivo === 'reembolso';
        if (motivo === 'reembolso') {
            if (freeze) {
                // Si ya estaba congelado por otra causa (staff, vencimiento) pasa a 'reembolso', la causa más estricta: si no,
                // un descongelado del staff con conservarReembolso lo liberaría. El estado del contenedor no cambia, y la
                // Zona de Hielo de la cuenta la sigue controlando Laravel (clientes.estado), no este motivo.
                congelar(s); s.frozenMotivo = 'reembolso';
                tocar.push(s); // detener un contenedor ya detenido es inocuo (304): reintentar no rompe nada
            } else if (porReembolso) {
                descongelar(s);
                tocar.push(s);
            }
        } else if (freeze) {
            congelar(s);
            if (!porReembolso) s.frozenMotivo = 'manual';
            tocar.push(s);
        } else if (!(porReembolso && conservarReembolso)) {
            descongelar(s);
            tocar.push(s);
        }
    }
    return tocar;
}

/** Cambios para el registro ({ set, unset }) de un servidor tocado por aplicarCongelado. */
function cambiosDeCongelado(s) {
    const set = { frozen: s.frozen };
    const unset = [];
    for (const k of ['frozenMotivo', 'frozenAt', 'hieloAvisos']) {
        if (s[k] === undefined) unset.push(k); else set[k] = s[k];
    }
    return { set, unset };
}

module.exports = { aplicarCongelado, cambiosDeCongelado, getServerEnv, validarPedidoDeploy, serverPackHabilitado, SERVER_PACK_NO_DISPONIBLE, SOFTWARE_POR_EDICION, SLUG_RE };
