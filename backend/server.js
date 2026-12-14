const express = require('express');
const http = require('http');
const { Server } = require('socket.io');
const Docker = require('dockerode');
const fs = require('fs');
const os = require('os');
const path = require('path');
const dns = require('dns').promises;
const net = require('net');
const { secretoValido, ordenDelCerebro, puedeOperar, accesoArchivos, crearLimitador, vistaCompartida, servidoresPropios } = require('./lib/acceso');
const permisos = require('./lib/permisos');
const { crearAutorizacion } = require('./lib/autorizacion');
const ajustes = require('./lib/ajustes');
const { aplicarCongelado, cambiosDeCongelado, getServerEnv, validarPedidoDeploy, SLUG_RE } = require('./lib/despliegue');
const archivos = require('./lib/archivos');
const contenedor = require('./lib/contenedor');
const capacidad = require('./lib/capacidad');
const { crearManejadorBot, crearListadorBot } = require('./lib/botservidor');
const { crearRegistro, SoloLectura } = require('./lib/registro');
const { reservarServidor } = require('./lib/reserva');
const { hayLugar } = require('./lib/lugar');
const { borrarServidor, datosAuditoriaBorrado } = require('./lib/borrado');
const auditoriaServidor = require('./lib/auditoriaServidor');
const hosts = require('./lib/hosts');
const limitesLib = require('./lib/limites');
const { crearLimpiador, opcionesDesdeEntorno: opcionesLimpiador } = require('./lib/limpiador');
const { crearLogsServidor, esCaida } = require('./lib/logsServidor');
const { anonimizarLog } = require('./lib/anonimizarLog');
const { crearVistasPrevias } = require('./lib/vistaPreviaIa');
const zonaHielo = require('./lib/zonaHielo');
const { serviciosDesdeEntorno } = require('./lib/servicios');
const { MongoClient } = require('mongoose').mongo;

// === INTEGRACIÓN FIREBASE ADMIN SDK (Seguridad) ===
// Laravel y el bot de Discord vistos desde Node: LARAVEL_URL / DISCORD_BOT_URL (lib/servicios.js). En la VPS, el puente interno.
const SERVICIOS = serviciosDesdeEntorno();
const admin = require('firebase-admin');
const serviceAccount = require('./firebase-adminsdk.json');

admin.initializeApp({
  credential: admin.credential.cert(serviceAccount)
});
// =================================================

const app = express();
const server = http.createServer(app);
const docker = new Docker({ socketPath: '/var/run/docker.sock' });

// Sin CORS: el navegador nunca llama a Node directo (todo pasa por nginx en el mismo origen).
app.disable('x-powered-by');
app.use(express.json());

// Configuramos Socket.io para la consola en vivo del frontend
const io = new Server(server, {
    cors: { origin: false }, // misma origen vía nginx; nada cross-site
});

// === MIDDLEWARE DE SEGURIDAD FRONTEND (Firebase) ===
const verificarTokenFirebase = async (req, res, next) => {
    const authHeader = req.headers.authorization;
    if (!authHeader || !authHeader.startsWith('Bearer ')) {
        return res.status(401).json({ error: 'Acceso no autorizado' });
    }
    try {
        const token = authHeader.split(' ')[1];
        req.user = await admin.auth().verifyIdToken(token);
        next();
    } catch (error) {
        return res.status(401).json({ error: 'Token inválido o expirado' });
    }
};

// === ALMACENAMIENTO DE DATOS ===
// Registro de servidores y fotos del log: MongoDB (lib/registro.js y lib/logsServidor.js). projects.json queda como copia de
// respaldo (sin correos) para el modo lectura. Mundos, mods y configuración: disco, en servers/<id>.
const DATA_DIR = path.join(__dirname, 'data');
const SERVERS_DIR = path.join(__dirname, 'servers');
const DOCKER_SERVERS_DIR = process.env.DOCKER_SERVERS_DIR || SERVERS_DIR;
const DB_FILE = path.join(DATA_DIR, 'projects.json');

// Estado de deploy en progreso (en memoria)
const deployStatus = {};
/** El deploy de este servidor sigue corriendo en este proceso (pull, creación o arranque de contenedores). */
const enDeploy = (serverId) => Boolean(deployStatus[serverId] && !deployStatus[serverId].done);
const EN_CREACION = 'El servidor se está creando. Esperá a que termine para eliminarlo.';
const SERVIDOR_FALLIDO = 'El despliegue no terminó a tiempo y se canceló. Eliminá este servidor y creá uno nuevo.';

// Asegurar que existan los directorios
if (!fs.existsSync(DATA_DIR)) fs.mkdirSync(DATA_DIR, { recursive: true });
if (!fs.existsSync(SERVERS_DIR)) fs.mkdirSync(SERVERS_DIR, { recursive: true });

// Conexión a MongoDB: la misma base que usa Laravel para la auditoría (DB_DSN y DB_DATABASE_MONGO, de core/.env).
let clienteMongo = null;
async function baseMongo() {
    const uri = process.env.MONGO_URI_SERVIDORES || process.env.DB_DSN;
    const nombre = process.env.MONGO_DB_SERVIDORES || process.env.DB_DATABASE_MONGO;
    if (!uri || !nombre) throw new Error('Faltan DB_DSN o DB_DATABASE_MONGO');
    if (!clienteMongo) clienteMongo = new MongoClient(uri, { serverSelectionTimeoutMS: 8000, appName: 'proservers-daemon' });
    try {
        await clienteMongo.connect();
    } catch (e) {
        try { await clienteMongo.close(); } catch {}
        clienteMongo = null; // el próximo intento arranca con un cliente nuevo
        throw new Error('MongoDB no responde (' + e.message.split('\n')[0].slice(0, 120) + ')');
    }
    return clienteMongo.db(nombre);
}

const registro = crearRegistro({ conectar: async () => (await baseMongo()).collection('servidores'), archivo: DB_FILE });

// Contenedores que el propio demonio detiene (apagar, reiniciar, borrar, congelar, recrear): su "die" no es una caída.
const paradasPropias = new Map();
const marcarParada = (serverId, ms = 120000) => paradasPropias.set(serverId, Date.now() + ms);

async function leerLogContenedor(serverId, lineas) {
    const buf = await docker.getContainer(`mc-${serverId}`).logs({ stdout: true, stderr: true, tail: lineas });
    return buf.toString('utf8');
}
const logsServidor = crearLogsServidor({
    conectar: async () => (await baseMongo()).collection('logs_servidor'),
    leerLog: leerLogContenedor,
    duenoDe: (serverId) => registro.ubicar(serverId)?.uid || null,
});

/** Respuesta común cuando el registro está en modo lectura (Mongo caído). */
function responderSoloLectura(res, e) {
    if (!(e instanceof SoloLectura)) return false;
    res.status(503).json({ success: false, codigo: e.codigo, error: e.message, message: e.message });
    return true;
}

// === MIDDLEWARE DE SEGURIDAD (Para rutas internas Laravel→Node) ===
const verificarCerebro = (req, res, next) => {
    // Sin token de usuario: Laravel nunca lo manda a estas rutas (ver ordenDelCerebro en lib/acceso.js).
    if (!ordenDelCerebro(req.headers, process.env.NODE_SECRET_KEY)) {
        console.warn('⚠️ Intento de acceso no autorizado al Demonio.', { ruta: req.path, conBearer: Boolean(req.headers.authorization) });
        return res.status(403).json({ error: 'Acceso denegado. Solo Laravel puede dar órdenes.' });
    }
    next();
};

async function registrarAuditoria(event, actorId, serverId, payload = {}) {
    if (!process.env.NODE_SECRET_KEY) return;

    try {
        await fetch(`${SERVICIOS.laravel}/api/internal/audit`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'x-daemon-secret': process.env.NODE_SECRET_KEY,
            },
            body: JSON.stringify({
                event,
                actor_type: 'daemon',
                actor_id: actorId,
                server_id: serverId,
                payload,
            }),
        });
    } catch (error) {
        console.warn(`[AUDIT] No se pudo persistir ${event}: ${error.message}`);
    }
}

// === RUTAS DEL FRONTEND: solo vía Laravel ===
// Exigen la firma de Laravel (x-daemon-secret) Y el token de Firebase del usuario.
// El uid sale SIEMPRE del token verificado; nada de lo que mande el navegador lo define.
const soloDesdeLaravel = (req, res, next) => {
    if (!secretoValido(req.headers['x-daemon-secret'], process.env.NODE_SECRET_KEY)) {
        return res.status(403).json({ error: 'Acceso denegado.' });
    }
    req.uid = req.user.uid;
    req.rol = String(req.headers['x-staff-role'] || 'usuario');
    req.planCliente = String(req.headers['x-plan'] || '');
    req.funciones = String(req.headers['x-funciones'] || ''); // funciones del plan según config/planes.php (Laravel)
    // Invitados de la cuenta y sus permisos: salen de SQL Server vía Laravel y solo se aceptan con la firma de Laravel.
    req.accesos = permisos.decodificarAccesos(req.headers['x-accesos']);
    if (req.body && typeof req.body === 'object') delete req.body.uid;
    next();
};

// Anti-saturación por usuario (Laravel ya limita antes; esto es la segunda barrera).
const limiteGeneral = crearLimitador(240, 60 * 1000);
const limiteDeploy = crearLimitador(5, 10 * 60 * 1000);
const limitarTasa = (req, res, next) => {
    if (!limiteGeneral(req.uid)) return res.status(429).json({ error: 'Demasiadas solicitudes. Esperá un minuto.' });
    if (req.method === 'POST' && ['/api/project/create', '/api/project/clone'].includes(req.originalUrl.split('?')[0]) && !limiteDeploy(req.uid)) {
        return res.status(429).json({ success: false, message: 'Límite de despliegues alcanzado. Probá en unos minutos.' });
    }
    next();
};

for (const prefijo of ['/api/project', '/api/server', '/api/curseforge', '/api/modrinth']) {
    app.use(prefijo, verificarTokenFirebase, soloDesdeLaravel, limitarTasa);
}

// Autorización por servidor (dueño, invitado con permiso exacto o ceo/admin): lib/autorizacion.js.
const baseArchivos = (req) => path.join(SERVERS_DIR, req.serverId);
const { sinPermiso, exigirPropiedad, soloDueno, exigirPermiso, permitirArchivo, negarCambioDeSoftware } = crearAutorizacion({ ubicarServidor, puedeOperar, archivos, permisos, baseArchivos });
app.use('/api/server', exigirPropiedad, exigirPermiso);

// Gestor de archivos: plan con la función "archivos" (todos los planes con precio) o staff, validado acá y en Laravel.
const exigirArchivos = (req, res, next) => accesoArchivos(req.funciones, req.rol)
    ? next()
    : res.status(403).json({ success: false, error: 'El gestor de archivos necesita un plan activo.' });

// === GESTOR DE ARCHIVOS: jaula en servers/<serverId>/, validada por lib/archivos ===
app.use('/api/files', verificarTokenFirebase, soloDesdeLaravel, limitarTasa, exigirPropiedad, exigirPermiso, exigirArchivos);
const conArchivos = (fn) => async (req, res) => {
    try {
        await fn(req, res);
    } catch (e) {
        const propio = e instanceof archivos.ErrorRuta;
        const status = propio ? e.status : e.code === 'ENOENT' ? 404 : e.code === 'ENOTEMPTY' ? 409 : 500;
        res.status(status).json({ success: false, error: propio ? e.message : e.code === 'ENOENT' ? 'No existe.' : 'Error de archivos: ' + e.message });
    }
};
const auditarArchivo = (req, accion, ruta) => void registrarAuditoria('files.' + accion, req.uid, req.serverId, { ruta });

app.get('/api/files/list', conArchivos((req, res) => { permitirArchivo(req, req.query.path); res.json({ success: true, ...archivos.listar(baseArchivos(req), req.query.path) }); }));
app.get('/api/files/content', conArchivos((req, res) => { permitirArchivo(req, req.query.path); res.json({ success: true, content: archivos.leerTexto(baseArchivos(req), req.query.path) }); }));
app.get('/api/files/download', conArchivos((req, res) => {
    permitirArchivo(req, req.query.path);
    const f = archivos.paraDescargar(baseArchivos(req), req.query.path);
    res.setHeader('Content-Type', 'application/octet-stream');
    res.setHeader('Content-Disposition', `attachment; filename*=UTF-8''${encodeURIComponent(f.nombre)}`);
    fs.createReadStream(f.abs).pipe(res);
}));
app.post('/api/files/save', conArchivos((req, res) => {
    permitirArchivo(req, req.body.path, { crear: true });
    archivos.guardarTexto(baseArchivos(req), req.body.path, req.body.content);
    auditarArchivo(req, 'save', req.body.path);
    res.json({ success: true });
}));
app.post('/api/files/upload', express.raw({ type: '*/*', limit: archivos.MAX_SUBIDA }), conArchivos((req, res) => {
    permitirArchivo(req, path.posix.join(String(req.query.path || ''), String(req.query.name || '')), { crear: true });
    archivos.subir(baseArchivos(req), req.query.path, String(req.query.name || ''), req.body);
    auditarArchivo(req, 'upload', `${req.query.path || ''}/${req.query.name || ''}`);
    res.json({ success: true });
}));
app.post('/api/files/mkdir', conArchivos((req, res) => {
    permitirArchivo(req, req.body.path, { crear: true });
    archivos.crearCarpeta(baseArchivos(req), req.body.path);
    res.json({ success: true });
}));
app.post('/api/files/rename', conArchivos((req, res) => {
    permitirArchivo(req, req.body.from);                      // de dónde sale
    permitirArchivo(req, req.body.to, { crear: true });       // y adónde va: hacen falta los dos permisos
    archivos.renombrar(baseArchivos(req), req.body.from, req.body.to);
    auditarArchivo(req, 'rename', `${req.body.from} -> ${req.body.to}`);
    res.json({ success: true });
}));
app.post('/api/files/delete', conArchivos((req, res) => {
    permitirArchivo(req, req.body.path);
    archivos.borrar(baseArchivos(req), req.body.path);
    auditarArchivo(req, 'delete', req.body.path);
    res.json({ success: true });
}));
app.use('/api/files', (err, req, res, next) => {
    if (err?.type === 'entity.too.large') return res.status(413).json({ success: false, error: 'El archivo supera 20 MB.' });
    next(err);
});

// === HELPER: Generar ID único para servidor ===
function generateId() {
    return 'srv-' + Date.now().toString(36) + '-' + Math.random().toString(36).substring(2, 8);
}

// Puerto TCP disponible: capacidad.puertoLibre() (lib/capacidad.js), dentro de la reserva (lib/reserva.js).

// === HELPER: Imagen Docker según edición/software ===
function getDockerImage(edition, software) {
    if (edition === 'bedrock') return 'itzg/minecraft-bedrock-server:latest';
    // Java: vanilla, paper, spigot, forge, fabric, etc.
    return 'itzg/minecraft-server:latest';
}

// === HOSTS DE JUEGO Y LÍMITES DEL PLAN ===
// Dónde corren los contenedores (lib/hosts.js): hoy un host, el motor de contenedores local. Con PUBLIC_IP el jugador entra
// directo a IP_PUBLICA:puerto (sin playit); sin PUBLIC_IP se usa el agente playit como antes.
const HOSTS = hosts.hostsDesdeEntorno(process.env);
const HOST_PRINCIPAL = HOSTS[0];
/** Host de un servidor ya creado (los viejos sin "host" son del principal). */
const hostDeServidor = (srv) => HOSTS.find(h => h.id === hosts.hostDe(srv, HOST_PRINCIPAL.id)) || HOST_PRINCIPAL;
/** Dirección para el jugador: IP_PUBLICA:puerto si el host tiene IP pública. */
const direccionDirecta = (srv) => { const ip = hostDeServidor(srv).ipPublica; return ip && srv?.port ? `${ip}:${srv.port}` : null; };
// Red de los contenedores: DOCKER_NETWORK (vacía = la red por defecto del motor). Sin configurar, la de siempre.
const RED_CONTENEDORES = process.env.DOCKER_NETWORK ?? 'minecraft-panel_minecraft-net';
const conRed = (hostConfig) => (RED_CONTENEDORES ? { ...hostConfig, NetworkMode: RED_CONTENEDORES } : hostConfig);

// Límites del plan (lib/limites.js), con la capacidad del host principal. Con varios hosts, el tope de RAM se calcula con
// ese host: alcanza mientras todos tengan la misma capacidad.
const RAM_FALLBACK_MB = limitesLib.RAM_FALLBACK_MB;
const topeRamMb = () => limitesLib.topeRamMb(HOST_PRINCIPAL.capacidad);
const limitesDePlan = (plan) => limitesLib.limitesDePlan(plan, HOST_PRINCIPAL.capacidad);

function ipPrivada(ip) {
    if (net.isIPv4(ip)) {
        const [a, b] = ip.split('.').map(Number);
        return a === 0 || a === 10 || a === 127 || a >= 224 || (a === 100 && b >= 64 && b <= 127)
            || (a === 169 && b === 254) || (a === 172 && b >= 16 && b <= 31) || (a === 192 && b === 168);
    }
    const v6 = ip.toLowerCase();
    if (v6.startsWith('::ffff:')) return ipPrivada(v6.slice(7));
    return v6 === '::' || v6 === '::1' || /^f[cd]/.test(v6) || /^fe[89ab]/.test(v6) || v6.startsWith('ff');
}

async function validarUrlPack(rawUrl) {
    let url = rawUrl;
    for (let salto = 0; salto <= 3; salto++) {
        let u;
        try { u = new URL(url); } catch { throw new Error('URL mal formada.'); }
        if (u.protocol !== 'https:') throw new Error('Solo se aceptan enlaces HTTPS.');
        if (u.username || u.password) throw new Error('La URL no puede incluir credenciales.');
        if (u.port && u.port !== '443') throw new Error('Solo se acepta el puerto 443.');

        const host = u.hostname.replace(/^\[|\]$/g, '');
        const ips = net.isIP(host) ? [host] : (await dns.lookup(host, { all: true }).catch(() => [])).map(r => r.address);
        if (!ips.length) throw new Error('No se pudo resolver el dominio.');
        if (ips.some(ipPrivada)) throw new Error('El destino apunta a una red privada.');

        const res = await fetch(u, { method: 'HEAD', redirect: 'manual', signal: AbortSignal.timeout(10000) })
            .catch(() => { throw new Error('El enlace no respondió.'); });
        if (res.status >= 300 && res.status < 400 && res.headers.get('location')) {
            url = new URL(res.headers.get('location'), u).toString();
            continue;
        }
        if (!res.ok) throw new Error(`El enlace respondió HTTP ${res.status}.`);

        const tipo = (res.headers.get('content-type') || '').split(';')[0].trim();
        const disposicion = res.headers.get('content-disposition') || '';
        const esZip = u.pathname.toLowerCase().endsWith('.zip') || /\.zip"?$/i.test(disposicion)
            || ['application/zip', 'application/x-zip-compressed'].includes(tipo);
        if (!esZip) throw new Error('El archivo debe ser un .zip.');
        const largo = Number(res.headers.get('content-length') || 0);
        if (largo > MAX_PACK_BYTES) throw new Error('El archivo supera el máximo de 2 GB.');
        return u.toString();
    }
    throw new Error('Demasiadas redirecciones.');
}

// ============================================================
// === RUTAS DEL DEMONIO (API para el Frontend) ===
// ============================================================

// --- Health Check ---
app.get('/ping', (req, res) => {
    res.json({ status: '🟢 Demonio Node.js en línea, blindado y esperando órdenes.', ramTopeMb: topeRamMb(), cpuTope: HOST_PRINCIPAL.capacidad.cpu, registro: registro.modo() });
});

// ============================================================
// === ADMIN (solo Laravel, autenticado con x-daemon-secret) ===
// Laravel valida el rol del staff; Node nunca queda expuesto al navegador.
// ============================================================

function ubicarServidor(serverId) {
    return registro.ubicar(serverId);
}

async function estadosDocker() {
    const mapa = new Map();
    try {
        const lista = await docker.listContainers({ all: true });
        for (const c of lista) mapa.set(c.Names[0].replace(/^\//, ''), c);
    } catch (e) {
        console.warn('[ADMIN] No se pudo consultar Docker:', e.message);
    }
    return mapa;
}

// Capacidad para el checkout (solo Laravel): ¿entra un servidor de este plan? Laravel la consulta antes de crear el cobro
// (lib/lugar.js). uid (opcional): el cliente que paga; sus servidores se reemplazan, no se suman.
app.get('/api/capacidad', verificarCerebro, (req, res) => {
    const memoria = Number(req.query.memoria_mb);
    const cpu = Number(req.query.cpu_cores);
    if (!Number.isInteger(memoria) || memoria < 512 || memoria > 1048576 || !Number.isFinite(cpu) || cpu <= 0 || cpu > 256) {
        return res.status(422).json({ success: false, error: 'memoria_mb y cpu_cores inválidos.' });
    }
    const uid = typeof req.query.uid === 'string' && req.query.uid.length <= 128 ? req.query.uid : null;
    const entra = hayLugar({ db: registro.comoDB(), uid, plan: { memoria_mb: memoria, cpu_cores: cpu }, hosts: HOSTS, ramPorDefectoMb: RAM_FALLBACK_MB });
    res.json({ success: true, entra });
});

app.get('/api/admin/all-servers', verificarCerebro, async (req, res) => {
    const estados = await estadosDocker();
    const db = registro.comoDB();
    const servers = Object.entries(db).flatMap(([uid, d]) => (d.servers || []).map(s => {
        const estado = estados.get(`mc-${s.id}`)?.State || 'missing';
        return { ...s, uid, containerStatus: estado, isRunning: estado === 'running' };
    }));
    res.json({ success: true, servers });
});

async function statsContenedor(info) {
    const st = await Promise.race([
        docker.getContainer(info.Id).stats({ stream: false }),
        new Promise((_, rej) => setTimeout(() => rej(new Error('timeout')), 5000)),
    ]);
    const cpuDelta = st.cpu_stats.cpu_usage.total_usage - st.precpu_stats.cpu_usage.total_usage;
    const sysDelta = st.cpu_stats.system_cpu_usage - st.precpu_stats.system_cpu_usage;
    const ncpu = st.cpu_stats.online_cpus || st.cpu_stats.cpu_usage.percpu_usage?.length || 1;
    const cpuPct = cpuDelta > 0 && sysDelta > 0 ? (cpuDelta / sysDelta) * ncpu * 100 : 0;
    const cache = st.memory_stats.stats?.inactive_file ?? st.memory_stats.stats?.cache ?? 0;
    return {
        cpuPct: Math.round(cpuPct * 10) / 10,
        ramMb: Math.round(((st.memory_stats.usage || 0) - cache) / 1048576),
        ramLimitMb: Math.round((st.memory_stats.limit || 0) / 1048576),
    };
}

app.get('/api/admin/telemetry', verificarCerebro, async (req, res) => {
    const inicio = Date.now();
    let dockerMs = null;
    try { await docker.ping(); dockerMs = Date.now() - inicio; } catch (e) { /* docker caído */ }

    const nucleos = os.cpus().length || 1;
    const total = os.totalmem();
    const libre = os.freemem();
    const disco = fs.statfsSync('/');
    const discoTotal = disco.blocks * disco.bsize;
    const discoLibre = disco.bavail * disco.bsize;

    const host = {
        cores: nucleos,
        load1: Math.round(os.loadavg()[0] * 100) / 100,
        cpuPct: Math.min(100, Math.round((os.loadavg()[0] / nucleos) * 1000) / 10),
        ramUsedMb: Math.round((total - libre) / 1048576),
        ramTotalMb: Math.round(total / 1048576),
        ramPct: Math.round(((total - libre) / total) * 1000) / 10,
        diskUsedGb: Math.round(((discoTotal - discoLibre) / 1073741824) * 10) / 10,
        diskTotalGb: Math.round((discoTotal / 1073741824) * 10) / 10,
        diskPct: Math.round(((discoTotal - discoLibre) / discoTotal) * 1000) / 10,
        uptimeSec: Math.round(os.uptime()),
        dockerPingMs: dockerMs,
    };

    const estados = await estadosDocker();
    const mc = [...estados.entries()].filter(([n]) => n.startsWith('mc-'));
    const containers = await Promise.all(mc.map(async ([nombre, info]) => {
        const base = { serverId: nombre.slice(3), name: nombre, state: info.State, cpuPct: 0, ramMb: 0, ramLimitMb: 0 };
        if (info.State !== 'running') return base;
        try { return { ...base, ...(await statsContenedor(info)) }; } catch (e) { return base; }
    }));

    res.json({ success: true, dockerUp: dockerMs !== null, host, containers });
});

app.post('/api/admin/server-action', verificarCerebro, async (req, res) => {
    const { serverId, action } = req.body;
    if (!serverId || !['start', 'stop', 'restart', 'delete'].includes(action)) {
        return res.status(400).json({ error: 'serverId y action (start|stop|restart|delete) son obligatorios.' });
    }
    const ubicado = ubicarServidor(serverId);
    if (ubicado?.srv.frozen && action !== 'stop' && action !== 'delete') {
        return res.status(423).json({ error: 'account_frozen', message: 'La cuenta está en Zona de Hielo.' });
    }
    if (action === 'delete' && ubicado && registro.modo() !== 'mongo') return responderSoloLectura(res, new SoloLectura());

    try {
        const mc = docker.getContainer(`mc-${serverId}`);
        const playit = docker.getContainer(`playit-${serverId}`);
        const ignorar = async (fn) => { try { await fn(); } catch (e) { if (![304, 404].includes(e.statusCode)) throw e; } };

        if (action !== 'start') marcarParada(serverId);
        if (action === 'start' && ubicado?.srv.status === 'fallido') return res.status(409).json({ error: 'server_failed', message: SERVIDOR_FALLIDO });
        if (action === 'start') { await mc.start(); await ignorar(() => playit.start()); }
        if (action === 'stop') { await ignorar(() => mc.stop()); await ignorar(() => playit.stop()); void logsServidor.foto(serverId, 'apagado'); }
        if (action === 'restart') { await logsServidor.foto(serverId, 'reinicio'); await mc.restart(); }
        if (action === 'delete') {
            // Con el candado del registro: no se intercala con una creación ni con el final de un deploy.
            const r = await registro.conCandado(async () => {
                if (enDeploy(serverId)) return { status: 409, error: 'deploy_in_progress', message: EN_CREACION };
                await ignorar(() => mc.remove({ force: true }));
                await ignorar(() => playit.remove({ force: true }));
                fs.rmSync(path.join(SERVERS_DIR, serverId), { recursive: true, force: true });
                if (registro.ubicar(serverId)) await registro.borrar(serverId);
                return null;
            });
            if (r) return res.status(r.status).json({ error: r.error, message: r.message });
        }
        res.json({ success: true });
    } catch (e) {
        if (e.statusCode === 404) return res.status(404).json({ error: 'container_not_found', message: 'El contenedor no existe.' });
        res.status(500).json({ error: 'Error en la acción: ' + e.message });
    }
});

// Zona de Hielo: detiene los contenedores del cliente y bloquea su arranque.
app.post('/api/admin/freeze', verificarCerebro, async (req, res) => {
    const { uid, freeze, motivo = null, conservarReembolso = false } = req.body;
    if (!uid || typeof freeze !== 'boolean') return res.status(400).json({ error: 'uid y freeze (boolean) son obligatorios.' });
    if (motivo !== null && motivo !== 'reembolso') return res.status(400).json({ error: 'motivo inválido.' });
    if (typeof conservarReembolso !== 'boolean') return res.status(400).json({ error: 'conservarReembolso debe ser boolean.' });

    if (registro.modo() !== 'mongo') return responderSoloLectura(res, new SoloLectura());
    const servers = registro.deUsuario(uid); // copias: se calculan los cambios y se guardan uno por uno
    const errores = [];
    const tocados = aplicarCongelado(servers, freeze, motivo, { conservarReembolso });
    // La marca se guarda antes de tocar Docker: aunque detener falle, el arranque ya queda bloqueado.
    try {
        for (const s of tocados) {
            await registro.actualizar(s.id, cambiosDeCongelado(s));
        }
    } catch (e) {
        if (responderSoloLectura(res, e)) return;
        return res.status(500).json({ success: false, error: 'No se pudo guardar la Zona de Hielo: ' + e.message });
    }
    for (const s of tocados) {
        if (freeze) marcarParada(s.id);
        for (const nombre of [`mc-${s.id}`, `playit-${s.id}`]) {
            try {
                const c = docker.getContainer(nombre);
                if (freeze) await c.stop(); else await c.start();
            } catch (e) { if (![304, 404].includes(e.statusCode)) errores.push(`${nombre}: ${e.message}`); }
        }
        if (freeze) void logsServidor.foto(s.id, 'apagado');
    }
    res.json({ success: errores.length === 0, afectados: tocados.length, errores });
});

// Zona de Hielo, retención (Laravel: zonahielo:procesar). Servidores congelados con su día de congelado; a los que no lo
// tienen (congelados antes de esta versión) se les fija hoy, así la cuenta de días empieza ahora y nunca antes.
app.get('/api/admin/zona-hielo', verificarCerebro, async (req, res) => {
    if (registro.modo() !== 'mongo') return responderSoloLectura(res, new SoloLectura());
    const servidores = [];
    for (const d of registro.congelados()) {
        if (!d.frozenAt) {
            d.frozenAt = new Date().toISOString();
            try { await registro.actualizar(d.id, { set: { frozenAt: d.frozenAt } }); } catch (e) {
                if (responderSoloLectura(res, e)) return;
                return res.status(500).json({ success: false, error: 'No se pudo guardar el día de congelado: ' + e.message });
            }
        }
        servidores.push({ id: d.id, name: d.name || d.id, dueno_uid: d.dueno_uid, cliente_id: d.cliente_id ?? null, frozenAt: d.frozenAt, hieloAvisos: Array.isArray(d.hieloAvisos) ? d.hieloAvisos : [] });
    }
    res.json({ success: true, servidores });
});

// Marca un aviso de la Zona de Hielo como enviado (día de suspensión), para no repetir el correo.
app.post('/api/admin/zona-hielo/aviso', verificarCerebro, async (req, res) => {
    const { serverId, dia } = req.body || {};
    const hit = ubicarServidor(serverId);
    if (!hit) return res.status(404).json({ success: false, error: 'Servidor no encontrado.' });
    if (!Number.isInteger(dia) || dia < 0 || dia > 365) return res.status(400).json({ success: false, error: 'dia inválido.' });
    const avisos = [...new Set([...(Array.isArray(hit.srv.hieloAvisos) ? hit.srv.hieloAvisos : []), dia])].sort((a, b) => a - b);
    try { await registro.actualizar(hit.srv.id, { set: { hieloAvisos: avisos } }); } catch (e) {
        if (responderSoloLectura(res, e)) return;
        return res.status(500).json({ success: false, error: e.message });
    }
    res.json({ success: true, hieloAvisos: avisos });
});

// Elimina SOLO los archivos del servidor (servers/<id>) cuando venció la retención. El registro queda con status
// "eliminado"; nada comercial se toca (eso vive en Laravel). El demonio vuelve a verificar que esté congelado y vencido.
app.post('/api/admin/zona-hielo/eliminar', verificarCerebro, async (req, res) => {
    const { serverId } = req.body || {};
    const dias = zonaHielo.diasRetencion(req.body?.dias);
    const hit = ubicarServidor(serverId);
    if (!hit) return res.status(404).json({ success: false, error: 'Servidor no encontrado.' });
    if (hit.srv.status === 'eliminado') return res.json({ success: true, yaEliminado: true, entradas: 0 });
    if (!hit.srv.frozen || !zonaHielo.vencido(hit.srv, dias)) {
        return res.status(409).json({ success: false, error: 'El servidor no está en Zona de Hielo o todavía no venció su plazo.' });
    }
    if (registro.modo() !== 'mongo') return responderSoloLectura(res, new SoloLectura());
    marcarParada(hit.srv.id);
    for (const nombre of [`mc-${hit.srv.id}`, `playit-${hit.srv.id}`]) {
        try { await docker.getContainer(nombre).stop(); } catch { /* ya detenido o inexistente */ }
    }
    let entradas;
    try { entradas = zonaHielo.eliminarArchivos(path.join(SERVERS_DIR, hit.srv.id)); } catch (e) {
        return res.status(500).json({ success: false, error: 'No se pudieron eliminar los archivos: ' + e.message });
    }
    try { await registro.actualizar(hit.srv.id, { set: { status: 'eliminado', archivosEliminadosAt: new Date().toISOString() } }); } catch (e) {
        if (responderSoloLectura(res, e)) return;
        return res.status(500).json({ success: false, error: 'Archivos eliminados, pero no se pudo guardar el estado: ' + e.message });
    }
    res.json({ success: true, entradas });
});

// Plan cambiado: aplica los nuevos límites de CPU y RAM a los contenedores existentes del cliente.
// El heap de la JVM (MEMORY) solo cambia cuando el servidor se vuelve a crear.
app.post('/api/admin/apply-limits', verificarCerebro, async (req, res) => {
    const { uid, plan } = req.body;
    if (!uid) return res.status(400).json({ error: 'uid es obligatorio.' });
    const limites = limitesDePlan(plan);
    if (registro.modo() !== 'mongo') return responderSoloLectura(res, new SoloLectura());
    const errores = [];
    let aplicados = 0;
    for (const s of registro.deUsuario(uid)) {
        try { await registro.actualizar(s.id, { set: { limits: limites } }); } catch (e) { errores.push(`${s.id}: ${e.message}`); continue; }
        try {
            await docker.getContainer(`mc-${s.id}`).update({
                Memory: limites.memoryMb * 1024 * 1024,
                MemorySwap: limites.memoryMb * 1024 * 1024,
                NanoCpus: Math.round(limites.cpuCores * 1e9),
            });
            aplicados++;
        } catch (e) { if (e.statusCode !== 404) errores.push(`${s.id}: ${e.message}`); }
    }
    res.json({ success: errores.length === 0, aplicados, limites, errores });
});

// Purga segura: solo imágenes huérfanas. Nunca borra contenedores ni volúmenes de clientes.
app.post('/api/admin/system-prune', verificarCerebro, async (req, res) => {
    try {
        const r = await docker.pruneImages({ filters: { dangling: ['true'] } });
        res.json({
            success: true,
            imagenesEliminadas: (r.ImagesDeleted || []).length,
            espacioLiberadoMb: Math.round((r.SpaceReclaimed || 0) / 1048576),
        });
    } catch (e) {
        res.status(500).json({ error: 'No se pudo purgar Docker: ' + e.message });
    }
});

app.post('/api/admin/global-broadcast', verificarCerebro, async (req, res) => {
    const { message, level = 'info', author = 'ProServers' } = req.body;
    if (typeof message !== 'string' || !message.trim() || message.length > 500) {
        return res.status(400).json({ error: 'El mensaje es obligatorio (máx. 500 caracteres).' });
    }
    const payload = { message: message.trim(), level, author, at: new Date().toISOString() };
    io.emit('global_broadcast', payload);

    let discord = 'omitido';
    try {
        const r = await fetch(`${SERVICIOS.bot}/api/bot/broadcast`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'x-daemon-secret': process.env.NODE_SECRET_KEY || '' },
            body: JSON.stringify(payload),
            signal: AbortSignal.timeout(5000),
        });
        discord = r.ok ? 'enviado' : `error ${r.status}`;
    } catch (e) { discord = 'bot inaccesible'; }

    res.json({ success: true, sockets: io.engine.clientsCount, discord });
});

// Log reciente de un servidor, para Mine AI. Solo Laravel (firma): Laravel ya autorizó al usuario, descuenta el crédito y
// llama al servicio Python (mineai/). El demonio no habla con ningún proveedor de IA.
// Dos pasos: sin "vista" lee el log, reemplaza IP y nombres de jugadores (lib/anonimizarLog) y lo guarda como vista previa
// para mostrárselo al administrador; con "vista" devuelve exactamente ese texto (el que se confirmó) para mandarlo.
const vistasPreviasIa = crearVistasPrevias();
app.post('/api/admin/server-log', verificarCerebro, async (req, res) => {
    const serverId = String(req.body?.serverId || '');
    if (!/^[a-z0-9-]{1,64}$/.test(serverId)) return res.status(400).json({ error: 'serverId inválido' });
    if (req.body?.vista !== undefined) {
        const log = vistasPreviasIa.tomar(serverId, req.body.vista);
        if (log === null) return res.status(410).json({ error: 'vista_vencida', message: 'La vista previa venció. Volvé a revisar el registro antes de enviarlo.' });
        void logsServidor.foto(serverId, 'mine_ai', { texto: log }); // lo mismo que analiza Mine AI (ya anonimizado)
        return res.json({ success: true, log });
    }
    try {
        const buf = await docker.getContainer(`mc-${serverId}`).logs({ stdout: true, stderr: true, tail: 200 });
        const { texto: log, jugadores, ips } = anonimizarLog(buf.toString('utf8').slice(-30000));
        res.json({ success: true, log, vista: vistasPreviasIa.guardar(serverId, log), reemplazos: { jugadores, ips } });
    } catch (e) {
        if (e.statusCode === 404) return res.status(404).json({ error: 'container_not_found', message: 'El servidor no existe. Volvé a desplegarlo.' });
        res.status(500).json({ error: 'No se pudo leer el registro: ' + e.message });
    }
});

// --- Verificar servidores del usuario ---
app.get('/api/project/check', (req, res) => {
    const db = registro.comoDB();
    // Zona de Hielo: hasta cuándo se pueden descargar los archivos (días de retención: Laravel, cabecera firmada).
    const dias = zonaHielo.diasRetencion(req.headers['x-retencion-dias']);
    const propios = (db[req.uid]?.servers || []).map(s => ({ ...s, hielo: zonaHielo.infoHielo(s, dias) }));
    // Servidores ajenos donde el usuario fue invitado (según Laravel; sin datos personales del dueño).
    const compartidos = Object.entries(db).filter(([uid]) => uid !== req.uid)
        .flatMap(([, d]) => (d.servers || []).filter(s => req.accesos?.has(s.id)).map(s => vistaCompartida(s, req.accesos.get(s.id).owner)));
    const servers = [...propios, ...compartidos];
    res.json({ exists: servers.length > 0, servers });
});

// --- Crear servidor (Deploy de contenedor Docker) ---
async function crearServidor(req, res) {
    const uid = req.uid;
    const { projectName, motd, edition, software, version, curseforgeFileId, modpackUrl } = req.body;
    // Cuenta comercial del dueño (Azure SQL): la agrega Laravel desde la sesión; el navegador no la puede definir.
    const enteroOnull = (v) => (Number.isInteger(v) && v > 0 ? v : null);
    const cuenta = { cliente_id: enteroOnull(req.body.cuenta?.cliente_id), suscripcion_id: enteroOnull(req.body.cuenta?.suscripcion_id) };

    if (!uid || !edition) {
        return res.status(400).json({ success: false, message: 'Faltan datos obligatorios (edition).' });
    }

    const errorPedido = validarPedidoDeploy(req.body);
    if (errorPedido) return res.status(422).json({ success: false, message: errorPedido });

    if (modpackUrl) {
        if (edition !== 'java') return res.status(422).json({ success: false, message: 'La instalación por URL es solo para Java.' });
        try {
            req.body.modpackUrl = await validarUrlPack(String(modpackUrl));
        } catch (e) {
            return res.status(422).json({ success: false, message: `URL rechazada: ${e.message}` });
        }
    }
    req.body.projectName = projectName.trim();

    const limites = limitesDePlan(req.body.plan);

    // SECCIÓN CRÍTICA (lib/reserva.js): con el candado del registro se controla capacidad y cupo, se elige el puerto y se da
    // de alta en MongoDB. Las creaciones pasan de a una: la segunda ve la RAM, la CPU y el puerto de la primera.
    let reserva;
    try {
        reserva = await reservarServidor({
            registro, uid, cuenta, plan: req.body.plan, limites, hosts: HOSTS, ramPorDefectoMb: RAM_FALLBACK_MB,
            generarId: generateId,
            armar: (serverId, port, host) => ({
                id: serverId,
                name: req.body.projectName,
                edition,
                software: software || 'vanilla',
                version: version || 'LATEST',
                port,
                containerName: `mc-${serverId}`,
                status: 'deploying',
                red: host.red, // directa (IP_PUBLICA:puerto) o playit
                limits: limites,
                motd: motd || 'Professional Server',
                createdAt: new Date().toISOString(),
            }),
        });
    } catch (e) {
        if (responderSoloLectura(res, e)) return;
        console.error('[DEPLOY] No se pudo registrar el servidor:', e.message);
        return res.status(e.code === 11000 ? 409 : 503).json({ success: false, message: 'No se pudo registrar el servidor. Probá de nuevo en unos segundos.' });
    }
    if (reserva.rechazo) {
        const rechazo = reserva.rechazo;
        void registrarAuditoria('server.deploy.rejected', uid, null, { motivo: rechazo.codigo });
        return res.status(rechazo.status).json({ success: false, codigo: rechazo.codigo, message: rechazo.message });
    }
    const serverRecord = reserva.record;
    const serverId = serverRecord.id;
    const port = serverRecord.port;
    if (req.clonDe) void registrarAuditoria('server.cloned', uid, serverId, auditoriaServidor.datosClon(req, req.clonDe, serverId));
    const host = reserva.host;
    const conPlayit = serverRecord.red === 'playit';

    const containerName = `mc-${serverId}`;
    const playitName = `playit-${serverId}`;
    const serverDataPath = path.join(SERVERS_DIR, serverId);
    const dockerServerDataPath = path.join(DOCKER_SERVERS_DIR, serverId);
    fs.mkdirSync(serverDataPath, { recursive: true });
    fs.mkdirSync(dockerServerDataPath, { recursive: true });

    // Iniciar estado de deploy
    deployStatus[serverId] = { step: 'Preparando contenedor...', pct: 10, done: false, error: null };

    console.log(`[DEPLOY] Creando servidor ${serverId} para ${uid} | ${edition}/${software}/${version} | Host: ${host.id} | Puerto: ${port} | Red: ${serverRecord.red}`);

    // Responder al frontend inmediatamente (el deploy sigue en background)
    res.json({ success: true, server: { ...serverRecord, direccion: direccionDirecta(serverRecord) } });

    // === DEPLOY ASÍNCRONO ===
    try {
        deployStatus[serverId] = { step: 'Descargando imagen Docker...', pct: 25, done: false, error: null };

        const image = getDockerImage(edition, software);
        const envVars = getServerEnv(req.body, port, limites);
        const internalPort = edition === 'bedrock' ? '19132/udp' : '25565/tcp';

        // Intentar pull de la imagen de MC
        deployStatus[serverId] = { step: 'Descargando imagen del servidor...', pct: 35, done: false, error: null };
        try {
            await new Promise((resolve, reject) => {
                docker.pull(image, (err, stream) => {
                    if (err) return reject(err);
                    let ultimo = 0;
                    docker.modem.followProgress(stream, (err) => err ? reject(err) : resolve(), (ev) => {
                        if (Date.now() - ultimo < 1000 || !ev.status) return;
                        ultimo = Date.now();
                        deployStatus[serverId] = { step: `Descargando imagen del servidor (${ev.status})...`, pct: 35, done: false, error: null };
                    });
                });
            });
        } catch (pullErr) { console.warn(`[DEPLOY] Pull warning: ${pullErr.message} — Intentando con imagen local`); }

        // Agente playit: solo en hosts sin IP pública.
        if (conPlayit) deployStatus[serverId] = { step: 'Descargando agente de red...', pct: 45, done: false, error: null };
        if (conPlayit) try {
            await new Promise((resolve, reject) => {
                docker.pull('pepaondrugs/playitgg-docker:latest', (err, stream) => {
                    if (err) return reject(err);
                    docker.modem.followProgress(stream, (err) => err ? reject(err) : resolve());
                });
            });
        } catch (pullErr) { console.warn(`[DEPLOY] Pull Playit warning — Intentando local`); }

        deployStatus[serverId] = { step: 'Creando contenedores...', pct: 60, done: false, error: null };

        // Crear el contenedor MC
        // HostIp: la IP del host donde se publica el puerto (MC_BIND_IP o PUBLIC_IP). Sin ella, la que fije el motor.
        const portBindings = {};
        portBindings[internalPort] = [host.ipBind ? { HostIp: host.ipBind, HostPort: String(port) } : { HostPort: String(port) }];

        const mcContainer = await docker.createContainer({
            Image: image,
            name: containerName,
            Env: envVars,
            HostConfig: conRed({
                PortBindings: portBindings,
                Binds: [`${dockerServerDataPath}:/data`],
                Memory: limites.memoryMb * 1024 * 1024,
                MemorySwap: limites.memoryMb * 1024 * 1024, // sin swap
                NanoCpus: Math.round(limites.cpuCores * 1e9),
                RestartPolicy: { Name: 'unless-stopped' },
            }),
            ExposedPorts: { [internalPort]: {} }
        });

        // Crear contenedor Playit (solo hosts sin IP pública)
        const playitContainer = conPlayit ? await docker.createContainer({
            Image: 'pepaondrugs/playitgg-docker:latest',
            name: playitName,
            HostConfig: conRed({
                RestartPolicy: { Name: 'unless-stopped' },
                Memory: 128 * 1024 * 1024 // 128MB RAM es suficiente para Playit
            })
        }) : null;

        deployStatus[serverId] = { step: 'Iniciando servidor y red...', pct: 80, done: false, error: null };

        await mcContainer.start();
        if (playitContainer) await playitContainer.start();

        // Cierre con el candado: si mientras tanto lo borraron (o el limpiador lo dio por fallido), no se marca en marcha.
        const cierre = await registro.conCandado(async () => {
            const actual = registro.ubicar(serverId)?.srv;
            if (!actual || actual.status !== 'deploying') return actual ? 'fallido' : 'borrado';
            deployStatus[serverId] = { step: '¡Servidor desplegado con éxito!', pct: 100, done: true, error: null };
            // Si Mongo falla, el arranque lo corrige mirando Docker
            try { await registro.actualizar(serverId, { set: { status: 'running', containerId: mcContainer.id } }); }
            catch (e) { console.warn(`[DEPLOY] ${serverId} quedó en marcha pero no se pudo guardar su estado: ${e.message}`); }
            return 'ok';
        });
        if (cierre !== 'ok') {
            // Borrado: sus contenedores quedaron huérfanos y se quitan. Fallido: se detienen, como hace el limpiador.
            marcarParada(serverId);
            for (const c of [mcContainer, playitContainer].filter(Boolean)) {
                try { await (cierre === 'borrado' ? c.remove({ force: true }) : c.stop()); } catch (e) { if (![304, 404].includes(e.statusCode)) console.warn(`[DEPLOY] ${serverId}: ${e.message}`); }
            }
            deployStatus[serverId] = { step: 'Deploy cancelado', pct: 100, done: true, error: cierre === 'borrado' ? 'El servidor se eliminó durante el despliegue.' : SERVIDOR_FALLIDO };
            console.warn(`[DEPLOY] ${serverId} terminó de crearse pero ya estaba ${cierre}: contenedores ${cierre === 'borrado' ? 'eliminados' : 'detenidos'}.`);
            void registrarAuditoria('server.deploy.cancelled', uid, serverId, { motivo: cierre });
            return;
        }

        console.log(`[DEPLOY] ✅ Servidor ${serverId} levantado (${serverRecord.red === 'directa' ? direccionDirecta(serverRecord) : 'túnel playit'}).`);
        void registrarAuditoria('server.deploy.completed', uid, serverId, { port, edition, software, host: host.id, red: serverRecord.red });

    } catch (deployErr) {
        console.error(`[DEPLOY] ❌ Error desplegando ${serverId}:`, deployErr.message);
        deployStatus[serverId] = { step: 'Error en el deploy', pct: 100, done: true, error: deployErr.message };

        // Marcar como error en el registro (con el candado; solo si sigue 'deploying': no pisa un borrado ni un 'fallido')
        try {
            await registro.conCandado(async () => {
                if (registro.ubicar(serverId)?.srv.status !== 'deploying') return;
                await registro.actualizar(serverId, { set: { status: 'error', error: deployErr.message, errorAt: new Date().toISOString() } });
            });
        } catch (e) { console.warn(`[DEPLOY] No se pudo guardar el error de ${serverId}: ${e.message}`); }
        void registrarAuditoria('server.deploy.failed', uid, serverId, { error: deployErr.message });
    }
}
app.post('/api/project/create', crearServidor);

// --- Estado del deploy en progreso ---
app.get('/api/project/deploy-status', exigirPropiedad, exigirPermiso, (req, res) => {
    const serverId = req.serverId;

    if (deployStatus[serverId]) return res.json(deployStatus[serverId]);

    const server = registro.ubicar(serverId)?.srv;

    if (!server) {
        return res.status(404).json({ step: 'Servidor no encontrado', pct: 100, done: true, error: 'Servidor no encontrado' });
    }

    if (server.status === 'running') {
        return res.json({ step: '¡Servidor desplegado con éxito!', pct: 100, done: true, error: null });
    }

    if (server.status === 'error') {
        return res.json({ step: 'Error en el deploy', pct: 100, done: true, error: server.error || 'El deploy falló.' });
    }

    if (server.status === 'fallido') {
        return res.json({ step: 'Deploy cancelado', pct: 100, done: true, error: SERVIDOR_FALLIDO });
    }

    // Sin estado en memoria y aún 'deploying': el demonio se reinició a mitad del deploy.
    return res.json({ step: 'Deploy interrumpido', pct: 100, done: true, error: 'El despliegue se interrumpió. Elimina este servidor y créalo de nuevo.' });
});

// --- Eliminar servidor ---
// Con el candado del registro y releyendo el servidor adentro: un borrado nunca se intercala con una creación (que podría
// tomar su puerto a mitad del borrado) ni con el final de su propio deploy. Si el deploy sigue en curso, 409.
app.post('/api/project/delete', exigirPropiedad, soloDueno, async (req, res) => {
    const { serverId } = req;
    const uid = req.servidor.uid; // dueño real (un ceo/admin puede borrar por él)
    if (registro.modo() !== 'mongo') return responderSoloLectura(res, new SoloLectura()); // antes de tocar Docker

    let r;
    try {
        r = await borrarServidor({
            registro, serverId, enDeploy,
            quitarRecursos: async (srv) => {
                marcarParada(serverId);
                for (const nombre of [srv.containerName || `mc-${serverId}`, `playit-${serverId}`]) {
                    const c = docker.getContainer(nombre);
                    try { await c.stop(); } catch {}
                    try { await c.remove({ force: true }); } catch {}
                }
                try { fs.rmSync(path.join(SERVERS_DIR, serverId), { recursive: true, force: true }); } catch {}
            },
        });
    } catch (e) {
        if (responderSoloLectura(res, e)) return;
        return res.status(500).json({ success: false, message: 'No se pudo eliminar el servidor: ' + e.message });
    }
    if (r) return res.status(r.status).json({ success: false, ...(r.codigo ? { codigo: r.codigo } : {}), message: r.message });

    void registrarAuditoria('server.deleted', req.uid, serverId, datosAuditoriaBorrado({ actorUid: req.uid, duenoUid: uid, srv: req.servidor.srv }));
    console.log(`[DELETE] ✅ Servidor ${serverId} eliminado para ${uid}`);
    res.json({ success: true, message: 'Servidor eliminado.' });
});

// --- Clonar servidor ---
app.post('/api/project/clone', exigirPropiedad, soloDueno, async (req, res) => {
    const original = req.servidor.srv;
    req.clonDe = original.id; // para server.cloned (crearServidor lo registra cuando el nuevo queda reservado)
    req.body = {
        projectName: `${original.name || 'Servidor'} (Clon)`.slice(0, 32).replace(/[^\p{L}\p{N} _.-]/gu, ''),
        motd: original.motd,
        edition: original.edition,
        software: ['Server Pack', 'modrinth'].includes(original.software) ? 'vanilla' : original.software,
        version: original.version || 'LATEST',
        plan: req.body?.plan, // límites del plan, inyectados por Laravel
        cuenta: req.body?.cuenta, // cliente y suscripción del dueño, inyectados por Laravel
    };
    return crearServidor(req, res);
});


// --- Obtener IP del servidor ---
app.post('/api/project/ip', exigirPropiedad, exigirPermiso, (req, res) => {
    const { srv } = req.servidor;

    // La IP pública del host del servidor + el puerto asignado. Sin IP pública (host con playit), address es null y la
    // dirección es la del túnel (/api/server/network).
    const ip = hostDeServidor(srv).ipPublica;
    res.json({ success: true, ip, port: srv.port, address: direccionDirecta(srv), red: hosts.redDe(srv) });
});

// ============================================================
// === RUTAS DE ACCIÓN DEL SERVIDOR (/api/server/*) ===
// ============================================================

// --- Estado del servidor (Online/Offline) ---
app.get('/api/server/status', async (req, res) => {
    const { serverId } = req.query;
    if (!serverId) return res.status(400).json({ error: 'Falta serverId' });

    try {
        const container = docker.getContainer(`mc-${serverId}`);
        const info = await container.inspect();
        const isRunning = info.State.Running;
        res.json({ online: isRunning, status: info.State.Status, startedAt: isRunning ? info.State.StartedAt : null, restarting: info.State.Restarting });
    } catch (e) {
        res.json({ online: false, status: e.statusCode === 404 ? 'missing' : 'offline' });
    }
});

// Acciones de energía: las usan las rutas web (/api/server/*) y la ruta del bot (/api/bot/servidor).
async function iniciarServidor(serverId) {
    const srv = registro.ubicar(serverId)?.srv;
    if (srv?.status === 'fallido') throw Object.assign(new Error(SERVIDOR_FALLIDO), { statusCode: 409 });
    const minecraftContainer = docker.getContainer(`mc-${serverId}`);
    try { await minecraftContainer.start(); } catch (error) {
        if (error.statusCode !== 304) throw error;
    }
    if (hosts.redDe(srv) === 'playit') try {
        await docker.getContainer(`playit-${serverId}`).start();
    } catch (error) {
        console.warn(`[SERVER] Playit no pudo iniciarse para ${serverId}: ${error.message}`);
    }
    return { message: 'Servidor iniciado.' };
}

async function detenerServidor(serverId) {
    marcarParada(serverId);
    try { await docker.getContainer(`mc-${serverId}`).stop(); } catch (error) {
        if (error.statusCode !== 304 && error.statusCode !== 404) throw error;
    }
    try { await docker.getContainer(`playit-${serverId}`).stop(); } catch (error) {
        if (error.statusCode !== 304 && error.statusCode !== 404) {
            console.warn(`[SERVER] Playit no pudo detenerse para ${serverId}: ${error.message}`);
        }
    }
    void logsServidor.foto(serverId, 'apagado'); // el contenedor detenido conserva su log
    return { message: 'Servidor detenido.' };
}

async function reiniciarServidor(serverId) {
    marcarParada(serverId);
    await logsServidor.foto(serverId, 'reinicio'); // antes de reiniciar: lo que pasó en la sesión que termina
    await docker.getContainer(`mc-${serverId}`).restart();
    if (hosts.redDe(registro.ubicar(serverId)?.srv) === 'playit') try {
        await docker.getContainer(`playit-${serverId}`).restart();
    } catch (error) {
        console.warn(`[SERVER] Playit no pudo reiniciarse para ${serverId}: ${error.message}`);
    }
    return { message: 'Servidor reiniciado.' };
}

// --- Zona de Hielo: descarga de los archivos en un ZIP (solo el dueño, servidor congelado o detenido, antes del plazo) ---
app.get('/api/server/descarga', zonaHielo.crearDescarga({
    ubicarServidor,
    encendido: async (serverId) => {
        try { return Boolean((await docker.getContainer(`mc-${serverId}`).inspect()).State.Running); } catch { return false; }
    },
    baseArchivos: (serverId) => path.join(SERVERS_DIR, serverId),
    auditar: (req, evento, datos) => void registrarAuditoria(evento, req.uid, req.serverId, datos),
}));

// --- Iniciar servidor ---
app.post('/api/server/start', async (req, res) => {
    const { serverId } = req.body;
    if (!serverId) return res.status(400).json({ error: 'Falta serverId' });
    if (ubicarServidor(serverId)?.srv.frozen) {
        return res.status(423).json({ error: 'Tu cuenta está en Zona de Hielo. Contacta a soporte.' });
    }

    const auditar = (ok, e) => void registrarAuditoria('server.power.start', req.uid, serverId, auditoriaServidor.datosEnergia(req, ok, e));
    try {
        const r = await iniciarServidor(serverId);
        auditar(true);
        res.json({ success: true, ...r });
    } catch (e) {
        auditar(false, e);
        if (e.statusCode === 409) return res.status(409).json({ error: 'server_failed', message: e.message });
        if (e.statusCode === 404) {
            return res.status(404).json({ error: 'container_not_found', message: 'El contenedor del servidor no existe.' });
        }
        res.status(500).json({ error: 'Error al iniciar: ' + e.message });
    }
});

// --- Detener servidor ---
app.post('/api/server/stop', async (req, res) => {
    const { serverId } = req.body;
    if (!serverId) return res.status(400).json({ error: 'Falta serverId' });

    const auditar = (ok, e) => void registrarAuditoria('server.power.stop', req.uid, serverId, auditoriaServidor.datosEnergia(req, ok, e));
    try {
        const r = await detenerServidor(serverId);
        auditar(true);
        res.json({ success: true, ...r });
    } catch (e) {
        auditar(false, e);
        res.status(500).json({ error: 'Error al detener: ' + e.message });
    }
});

// --- Reiniciar servidor ---
app.post('/api/server/restart', async (req, res) => {
    const { serverId } = req.body;
    if (!serverId) return res.status(400).json({ error: 'Falta serverId' });

    const auditar = (ok, e) => void registrarAuditoria('server.power.restart', req.uid, serverId, auditoriaServidor.datosEnergia(req, ok, e));
    try {
        const r = await reiniciarServidor(serverId);
        auditar(true);
        res.json({ success: true, ...r });
    } catch (e) {
        auditar(false, e);
        res.status(500).json({ error: 'Error al reiniciar: ' + e.message });
    }
});

// --- Ejecuta un comando dentro del contenedor y devuelve su salida (con tope de tiempo) ---
async function ejecutar(container, cmd, ms = 6000) {
    const exec = await container.exec({ Cmd: cmd, AttachStdout: true, AttachStderr: true, Tty: true });
    const stream = await exec.start({ hijack: true, stdin: false, Tty: true });
    return new Promise((resolve, reject) => {
        let out = '';
        const fin = () => { clearTimeout(t); resolve(out.slice(0, 20000)); };
        const t = setTimeout(() => { stream.destroy(); resolve(out); }, ms);
        stream.on('data', d => { out += d.toString('utf8'); });
        stream.on('end', fin);
        stream.on('close', fin);
        stream.on('error', e => { clearTimeout(t); reject(e); });
    });
}

// --- Enviar comandos a la consola (Java: rcon-cli · Bedrock: send-command) ---
app.post('/api/server/command', async (req, res) => {
    const command = typeof req.body.command === 'string' ? req.body.command.trim() : '';
    if (!command || command.length > 300 || /[\r\n]/.test(command)) return res.status(422).json({ error: 'Comando inválido (una línea, hasta 300 caracteres).' });
    const bedrock = req.servidor.srv.edition === 'bedrock';
    const auditar = (ok) => void registrarAuditoria('server.console.command', req.uid, req.serverId, auditoriaServidor.datosComando(req, command, ok));
    try {
        const salida = await ejecutar(docker.getContainer(`mc-${req.serverId}`), bedrock ? ['send-command', command] : ['rcon-cli', command]);
        auditar(true);
        res.json({ success: true, output: salida.replace(/\x1b\[[0-9;]*[A-Za-z]/g, '').trim() });
    } catch (e) {
        auditar(false);
        if (e.statusCode === 409) return res.status(409).json({ error: 'El servidor está detenido. Inicialo para usar la consola.' });
        res.status(500).json({ error: e.message });
    }
});

// --- Jugadores conectados (solo Java: Bedrock no expone RCON) ---
app.get('/api/server/players', async (req, res) => {
    if (req.servidor.srv.edition === 'bedrock') return res.json({ supported: false });
    try {
        const r = ajustes.parsearJugadores(await ejecutar(docker.getContainer(`mc-${req.serverId}`), ['rcon-cli', 'list'], 4000));
        res.json(r ? { supported: true, ...r } : { supported: true, online: 0, max: null, players: [], arrancando: true });
    } catch (e) {
        res.json({ supported: true, online: 0, max: null, players: [], detenido: true });
    }
});

// --- Configuración del servidor (versión, RAM, jugadores y server.properties) ---
// Cambiar variables de entorno exige recrear el contenedor; el mundo vive en el volumen y no se toca.
const enOperacion = new Set();
const MB = 1048576;

const recrearMc = (serverId, envNuevo, memoryMb) => contenedor.recrear(docker, `mc-${serverId}`, envNuevo, memoryMb);

// === ACCESO COMPARTIDO ===
// Los invitados y sus permisos viven en SQL Server y los administra Laravel (/api/server/members*). Acá solo se aplican:
// la cabecera x-accesos (firmada con el secreto) dice a qué servidores tiene acceso la cuenta y con qué permisos.

app.get('/api/server/settings', async (req, res) => {
    try {
        const info = await docker.getContainer(`mc-${req.serverId}`).inspect();
        res.json({ success: true, settings: ajustes.ajustesActuales(req.servidor.srv, info.Config.Env, info.HostConfig.Memory, topeRamMb()) });
    } catch (e) {
        if (e.statusCode === 404) return res.status(404).json({ success: false, error: 'El contenedor no existe. Volvé a desplegar el servidor.' });
        res.status(500).json({ success: false, error: e.message });
    }
});

app.post('/api/server/settings', async (req, res) => {
    const { serverId } = req;
    const { srv, uid } = req.servidor;
    if (srv.frozen) return res.status(423).json({ success: false, error: 'Tu cuenta está en Zona de Hielo. Contactá a soporte.' });
    if (!['ceo', 'admin'].includes(req.rol) && !req.planCliente && !req.servidor.miembro) return res.status(403).json({ success: false, error: 'Necesitás un plan activo para cambiar la configuración.' });
    if (enOperacion.has(serverId)) return res.status(409).json({ success: false, error: 'Ya hay un cambio en curso en este servidor.' });
    if (registro.modo() !== 'mongo') return responderSoloLectura(res, new SoloLectura()); // antes de recrear el contenedor

    enOperacion.add(serverId);
    try {
        const info = await docker.getContainer(`mc-${serverId}`).inspect();
        const v = ajustes.validarAjustes(req.body, srv, info.Config.Env, topeRamMb());
        if (v.error) return res.status(422).json({ success: false, error: v.error });

        // Cambiar la versión es tocar el software del servidor: un invitado necesita además el permiso "software".
        if (negarCambioDeSoftware(req, v.cambios, ajustes.leerEnv(info.Config.Env).VERSION)) return sinPermiso(res);

        marcarParada(serverId);
        await recrearMc(serverId, ajustes.mezclarEnv(info.Config.Env, v.cambios), v.memoryMb);

        const motd = v.cambios.MOTD ?? v.cambios.SERVER_NAME;
        const set = { ...(motd !== undefined ? { motd } : {}), ...(v.cambios.VERSION ? { version: v.cambios.VERSION } : {}) };
        try { await registro.actualizar(serverId, { set }); }
        catch (e) { console.warn(`[SETTINGS] ${serverId}: configuración aplicada, pero no se pudo guardar en el registro: ${e.message}`); }
        void registrarAuditoria('server.settings.updated', req.uid, serverId, { memoryMb: v.memoryMb, cambios: Object.keys(v.cambios) });
        res.json({ success: true, reiniciado: info.State.Running });
    } catch (e) {
        if (e.statusCode === 404) return res.status(404).json({ success: false, error: 'El contenedor no existe. Volvé a desplegar el servidor.' });
        res.status(500).json({ success: false, error: 'No se pudo aplicar la configuración: ' + e.message });
    } finally {
        enOperacion.delete(serverId);
    }
});

// --- CurseForge API Proxy (Corregido y blindado contra errores de formato) ---
app.get('/api/curseforge/search', async (req, res) => {
    try {
        const params = new URLSearchParams(req.query);
        const cfUrl = `https://api.curseforge.com/v1/mods/search?gameId=432&${params.toString()}`;

        let apiKey = process.env.CURSEFORGE_API_KEY || '';
        apiKey = apiKey.replace(/^"|"$/g, '').trim();

        const response = await fetch(cfUrl, {
            headers: {
                'x-api-key': apiKey,
                'Accept': 'application/json'
            }
        });

        const textData = await response.text();

        try {
            const jsonData = JSON.parse(textData);
            return res.json(jsonData);
        } catch (parseErr) {
            console.error("Error parseando CurseForge:", textData);
            return res.status(500).json({ error: 'La API de CurseForge devolvió un formato no válido (Revisá tu API Key).' });
        }

    } catch (err) {
        res.status(500).json({ error: 'Error consultando CurseForge: ' + err.message });
    }
});

app.get('/api/curseforge/files', async (req, res) => {
    try {
        const { modId } = req.query;
        const cfUrl = `https://api.curseforge.com/v1/mods/${modId}/files`;

        let apiKey = process.env.CURSEFORGE_API_KEY || '';
        apiKey = apiKey.replace(/^"|"$/g, '').trim();

        const response = await fetch(cfUrl, {
            headers: {
                'x-api-key': apiKey,
                'Accept': 'application/json'
            }
        });

        const textData = await response.text();

        try {
            const jsonData = JSON.parse(textData);
            return res.json(jsonData);
        } catch (parseErr) {
            console.error("Error parseando ficheros CurseForge:", textData);
            return res.status(500).json({ error: 'Error al interpretar la respuesta de CurseForge.' });
        }

    } catch (err) {
        res.status(500).json({ error: 'Error consultando CurseForge: ' + err.message });
    }
});

// --- Modrinth API Proxy (API pública, sin key) ---
const MODRINTH_API = 'https://api.modrinth.com/v2';
const modrinthGet = async (res, url) => {
    try {
        const r = await fetch(url, { headers: { 'User-Agent': 'ProServers-Daemon/1.0' }, signal: AbortSignal.timeout(10000) });
        if (!r.ok) return res.status(502).json({ error: `Modrinth respondió HTTP ${r.status}.` });
        return res.json(await r.json());
    } catch (err) {
        return res.status(502).json({ error: 'Error consultando Modrinth: ' + err.message });
    }
};

app.get('/api/modrinth/search', (req, res) => {
    const params = new URLSearchParams({
        query: String(req.query.query || '').slice(0, 80),
        facets: JSON.stringify([['project_type:modpack'], ['server_side:required', 'server_side:optional']]),
        index: 'downloads',
        limit: '24',
    });
    return modrinthGet(res, `${MODRINTH_API}/search?${params}`);
});

app.get('/api/modrinth/versions', (req, res) => {
    const slug = String(req.query.slug || '');
    if (!SLUG_RE.test(slug)) return res.status(422).json({ error: 'Slug inválido.' });
    return modrinthGet(res, `${MODRINTH_API}/project/${encodeURIComponent(slug)}/version`);
});

// === Rutas internas Laravel -> Node ===
const recibirOrdenLaravel = (req, res) => {
    const clienteId = req.body.cliente_id || req.body.firebase_uid || req.body.uid;
    const plan = req.body.plan_activo || req.body.plan || req.body.newPlan;

    if (!clienteId || !plan) {
        return res.status(400).json({ error: 'cliente_id/firebase_uid y plan son obligatorios.' });
    }

    console.log(`[ORDEN RECIBIDA] Laravel solicita operar servidor para Cliente: ${clienteId} | Plan: ${plan}`);

    return res.status(202).json({
        status: 'accepted',
        message: 'Orden recibida por el demonio. La operación queda encolada.'
    });
};

// === BOT DE DISCORD: el dueño controla su servidor (solo x-daemon-secret; el dueño se resuelve por discord_id en Laravel) ===
async function resolverUidDiscord(discordId) {
    try {
        const r = await fetch(`${SERVICIOS.laravel}/api/internal/bot/resolver-dueno`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'x-daemon-secret': process.env.NODE_SECRET_KEY || '' },
            body: JSON.stringify({ discord_id: discordId }),
            signal: AbortSignal.timeout(15000),
        });
        return r.ok ? (await r.json()).uid || null : null;
    } catch (e) {
        console.warn('[BOT] No se pudo resolver el dueño:', e.message);
        return null;
    }
}
const permitirAccionBot = crearLimitador(20, 60 * 1000);
app.post('/api/bot/servidor', crearManejadorBot({
    secreto: process.env.NODE_SECRET_KEY,
    permitir: permitirAccionBot,
    auditar: registrarAuditoria,
    ubicarServidor,
    acciones: { iniciar: iniciarServidor, detener: detenerServidor, reiniciar: reiniciarServidor },
    comando: async (serverId, srv, texto) => {
        const salida = await ejecutar(docker.getContainer(`mc-${serverId}`), ['rcon-cli', texto]);
        return salida.replace(/\x1b\[[0-9;]*[A-Za-z]/g, '').trim();
    },
    estado: async (serverId) => {
        try { return (await docker.getContainer(`mc-${serverId}`).inspect()).State.Running ? 'running' : 'stopped'; }
        catch { return 'stopped'; }
    },
    resolverUid: resolverUidDiscord,
}));
app.post('/api/bot/servidores', crearListadorBot({
    secreto: process.env.NODE_SECRET_KEY,
    resolverUid: resolverUidDiscord,
    listarServidores: (uid) => registro.deUsuario(uid),
}));

// === Acceso compartido: llamadas internas de Laravel (solo con el secreto compartido) ===
// Quién es el dueño de un servidor: Laravel lo necesita para saber quién puede administrar el acceso.
app.get('/api/internal/dueno', verificarCerebro, (req, res) => {
    const hit = ubicarServidor(String(req.query.serverId || ''));
    if (!hit) return res.status(404).json({ error: 'Servidor no encontrado.' });
    res.json({ uid: hit.uid, nombre: hit.srv.ownerName || null });
});
// Cuántos servidores tiene la cuenta como dueña: con 0 y un plan pago, el panel muestra "Preparando tu servidor".
app.get('/api/internal/servidores-propios', verificarCerebro, (req, res) => {
    res.json({ cantidad: servidoresPropios(registro.comoDB(), String(req.query.uid || '')) });
});
// El acceso de una cuenta cambió o se quitó: se cortan ya sus consolas en vivo de ese servidor.
app.post('/api/internal/acceso-cambiado', verificarCerebro, (req, res) => {
    cortarConsolasDeInvitado(String(req.body?.serverId || ''), String(req.body?.uid || ''));
    res.json({ success: true });
});
// Invitados que el acceso compartido anterior guardaba en projects.json: Laravel los importa a SQL Server una vez (accesos:importar-heredados).
app.get('/api/internal/miembros-heredados', verificarCerebro, (req, res) => {
    const servidores = [];
    for (const [duenoUid, d] of Object.entries(registro.comoDB())) {
        for (const srv of d.servers || []) {
            if (Array.isArray(srv.members) && srv.members.length) servidores.push({ serverId: srv.id, duenoUid, miembros: srv.members.map(m => ({ uid: String(m.uid) })) });
        }
    }
    res.json({ servidores });
});

app.post('/daemon/server/start', verificarCerebro, recibirOrdenLaravel);
app.post('/api/internal/deploy', verificarCerebro, recibirOrdenLaravel);
app.post('/api/internal/upgrade-plan', verificarCerebro, recibirOrdenLaravel);

app.post('/daemon/server/destroy-forced', verificarCerebro, async (req, res) => {
    const { firebase_uid: uid } = req.body;
    if (!uid) return res.status(400).json({ success: false, error: 'Falta firebase_uid.' });

    if (registro.modo() !== 'mongo') return responderSoloLectura(res, new SoloLectura()); // antes de borrar nada
    // Con el candado del registro: una creación de este usuario no se intercala con la purga (si un deploy termina después,
    // encuentra el servidor borrado y quita sus contenedores).
    const { destroyed, failures } = await registro.conCandado(async () => {
    const servers = registro.deUsuario(uid);
    const destroyed = [];
    const failures = [];

    for (const serverRecord of servers) {
        const serverId = serverRecord.id;
        marcarParada(serverId);
        for (const containerName of [serverRecord.containerName || `mc-${serverId}`, `playit-${serverId}`]) {
            try {
                const container = docker.getContainer(containerName);
                try { await container.stop({ t: 15 }); } catch (error) {
                    if (error.statusCode !== 304 && error.statusCode !== 404) throw error;
                }
                try { await container.remove({ force: true }); } catch (error) {
                    if (error.statusCode !== 404) throw error;
                }
            } catch (error) {
                failures.push({ serverId, containerName, error: error.message });
            }
        }

        try {
            fs.rmSync(path.join(DOCKER_SERVERS_DIR, serverId), { recursive: true, force: true });
            destroyed.push(serverId);
        } catch (error) {
            failures.push({ serverId, error: error.message });
        }
    }

    try { await registro.borrarDeUsuario(uid); } catch (e) { failures.push({ registro: true, error: e.message }); }
    return { destroyed, failures };
    });
    await registrarAuditoria('server.refund.purge.completed', uid, null, { destroyed, failures });

    return res.status(failures.length ? 500 : 200).json({
        success: failures.length === 0,
        destroyed,
        failures,
    });
});

// --- Red Playit.gg: estado del agente, enlace de reclamo, direcciones y destino local del túnel ---
app.get('/api/server/network', async (req, res) => {
    const { srv } = req.servidor;
    const bedrock = srv.edition === 'bedrock';
    const base = {
        red: hosts.redDe(srv),
        destino: { host: `mc-${req.serverId}`, puerto: bedrock ? 19132 : 25565, protocolo: bedrock ? 'UDP' : 'TCP' },
        directa: direccionDirecta(srv),
    };
    // Conexión directa (host con IP pública): no hay agente playit que consultar.
    if (base.red === 'directa') return res.json({ success: true, ...base, agente: 'directa', claimUrl: null, direcciones: [], logs: '' });
    try {
        const c = docker.getContainer(`playit-${req.serverId}`);
        const info = await c.inspect();
        const logs = (await c.logs({ stdout: true, stderr: true, tail: 200 })).toString('utf8');
        const p = ajustes.parsearPlayit(logs);
        const recientes = ajustes.parsearPlayit(logs.split('\n').slice(-25).join('\n'));
        const estado = !info.State.Running ? 'detenido' : recientes.claimUrl ? 'pendiente' : 'conectado';
        res.json({ success: true, ...base, agente: estado, claimUrl: estado === 'pendiente' ? recientes.claimUrl : null, direcciones: p.direcciones, logs: logs.replace(/\x1b\[[0-9;]*[A-Za-z]/g, '').split('\n').slice(-60).join('\n') });
    } catch (e) {
        if (e.statusCode === 404) return res.json({ success: true, ...base, agente: 'sin-agente', claimUrl: null, direcciones: [], logs: '' });
        res.status(500).json({ success: false, error: e.message });
    }
});

// Reinicia el agente o lo regenera (agente nuevo = enlace de reclamo nuevo; el túnel anterior deja de funcionar).
app.post('/api/server/network/reset', async (req, res) => {
    const { serverId } = req;
    const modo = req.body?.modo === 'regenerar' ? 'regenerar' : 'reiniciar';
    if (req.servidor.srv.frozen) return res.status(423).json({ success: false, error: 'Tu cuenta está en Zona de Hielo. Contactá a soporte.' });
    if (hosts.redDe(req.servidor.srv) === 'directa') return res.status(409).json({ success: false, error: 'Este servidor se conecta directo por IP y puerto: no usa agente de red.' });
    if (enOperacion.has('net-' + serverId)) return res.status(409).json({ success: false, error: 'Ya hay una operación de red en curso.' });
    enOperacion.add('net-' + serverId);
    try {
        const nombre = `playit-${serverId}`;
        if (modo === 'reiniciar') {
            await docker.getContainer(nombre).restart();
        } else {
            try { await docker.getContainer(nombre).remove({ force: true }); } catch (e) { if (e.statusCode !== 404) throw e; }
            const nuevo = await docker.createContainer({
                Image: 'pepaondrugs/playitgg-docker:latest',
                name: nombre,
                HostConfig: conRed({ RestartPolicy: { Name: 'unless-stopped' }, Memory: 128 * MB }),
            });
            await nuevo.start();
        }
        void registrarAuditoria('server.network.' + modo, req.uid, serverId, {});
        res.json({ success: true, modo });
    } catch (e) {
        if (e.statusCode === 404) return res.status(404).json({ success: false, error: 'El agente de red no existe. Usá "Regenerar agente".' });
        res.status(500).json({ success: false, error: e.message });
    } finally {
        enOperacion.delete('net-' + serverId);
    }
});

// --- Ver Logs de Playit (Para el túnel de red) ---
app.get('/api/server/playitlogs', async (req, res) => {
    try {
        const pContainer = docker.getContainer(`playit-${req.query.serverId}`);
        const logs = await pContainer.logs({ stdout: true, stderr: true, tail: 50 });
        res.json({ logs: logs.toString('utf8') });
    } catch (e) {
        res.json({ logs: 'Aguardando inicialización del túnel...' });
    }
});

// --- Ver Stats (Para la gráfica de RAM/CPU) ---
app.get('/api/server/stats', async (req, res) => {
    try {
        const st = await docker.getContainer(`mc-${req.serverId}`).stats({ stream: false });
        const cpuDelta = (st.cpu_stats?.cpu_usage?.total_usage || 0) - (st.precpu_stats?.cpu_usage?.total_usage || 0);
        const sysDelta = (st.cpu_stats?.system_cpu_usage || 0) - (st.precpu_stats?.system_cpu_usage || 0);
        const cores = st.cpu_stats?.online_cpus || 1;
        const cpuPct = sysDelta > 0 && cpuDelta > 0 ? (cpuDelta / sysDelta) * cores * 100 : 0;
        const cache = st.memory_stats?.stats?.inactive_file ?? st.memory_stats?.stats?.cache ?? 0;
        const usadoMb = Math.max(0, ((st.memory_stats?.usage || 0) - cache) / 1048576);
        res.json({ cpu: `${cpuPct.toFixed(1)}%`, ram: String(Math.round(usadoMb)), ramLimit: Math.round((st.memory_stats?.limit || 0) / 1048576), online: true });
    } catch (e) {
        res.json({ cpu: '0%', ram: '0', ramLimit: 0, online: false });
    }
});

// === WEBSOCKETS (Consola en Vivo) ===
io.use(async (socket, next) => {
    try {
        const token = socket.handshake.auth?.token || socket.handshake.query?.token;
        if (!token) return next(new Error('Token requerido'));
        socket.user = await admin.auth().verifyIdToken(token);
        next();
    } catch (error) {
        next(new Error('Token inválido o expirado'));
    }
});

// Consola en vivo de un invitado: la consola no pasa por Laravel, así que el demonio le pregunta a Laravel en cada conexión
// (y cada 30 s mientras dure) qué permisos tiene. Si Laravel no responde, se corta: nunca se supone que sí.
const PERMISO_REGISTRO = 'registro';
const consolasDeInvitados = new Map(); // `${serverId}|${uid}` → sockets abiertos

async function consultarAcceso(serverId, uid) {
    if (!process.env.NODE_SECRET_KEY) return null;
    try {
        const r = await fetch(`${SERVICIOS.laravel}/api/internal/acceso/consultar`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'x-daemon-secret': process.env.NODE_SECRET_KEY },
            body: JSON.stringify({ serverId, uid }),
            signal: AbortSignal.timeout(5000),
        });
        if (!r.ok) return null;
        const j = await r.json();
        return Array.isArray(j.permisos) ? j.permisos.filter(k => permisos.DELEGABLES.includes(k)) : null;
    } catch {
        return null;
    }
}

function cortarConsolasDeInvitado(serverId, uid) {
    for (const sk of [...(consolasDeInvitados.get(`${serverId}|${uid}`) || [])]) {
        sk.emit('error', 'Tu acceso a este servidor cambió. Volvé a entrar.');
        sk.disconnect(true);
    }
}

io.on('connection', async (socket) => {
    console.log('🌐 Cliente conectado al WebSocket (Consola)');

    const serverId = socket.handshake.query.serverId;
    if (serverId) {
        const id = String(serverId);
        const hit = ubicarServidor(id);
        const uid = socket.user.uid;
        let permitido = Boolean(hit) && hit.uid === uid;
        if (hit && !permitido) {
            const concedidos = await consultarAcceso(id, uid);
            permitido = Array.isArray(concedidos) && concedidos.includes(PERMISO_REGISTRO);
            if (permitido) {
                const clave = `${id}|${uid}`;
                if (!consolasDeInvitados.has(clave)) consolasDeInvitados.set(clave, new Set());
                consolasDeInvitados.get(clave).add(socket);
                const revisar = setInterval(async () => {
                    const p = await consultarAcceso(id, uid);
                    if (!(Array.isArray(p) && p.includes(PERMISO_REGISTRO))) cortarConsolasDeInvitado(id, uid);
                }, 30000);
                socket.on('disconnect', () => {
                    clearInterval(revisar);
                    const set = consolasDeInvitados.get(clave);
                    set?.delete(socket);
                    if (set && !set.size) consolasDeInvitados.delete(clave);
                });
            }
        }
        if (!permitido) {
            socket.emit('error', 'No tenés permisos para ver este servidor.');
            return socket.disconnect(true);
        }

        try {
            const container = docker.getContainer(`mc-${serverId}`);
            const logStream = await container.logs({ follow: true, stdout: true, stderr: true, tail: 100 });
            logStream.on('data', chunk => socket.emit('log', chunk.toString('utf8')));
            socket.on('disconnect', () => logStream.destroy()); // sin esto cada pestaña cerrada dejaba un stream abierto
        } catch (e) {}
    }

    socket.on('disconnect', () => {
        console.log('🔌 Cliente desconectado');
    });
});

// === CAÍDAS: Docker avisa cuando un contenedor mc-* muere solo (código anormal o falta de memoria) ===
function vigilarCaidas() {
    docker.getEvents({ filters: { type: ['container'], event: ['die', 'oom'] } }, (err, stream) => {
        if (err) { console.warn('[CAIDAS] Sin eventos de Docker:', err.message); return setTimeout(vigilarCaidas, 10000).unref(); }
        let resto = '';
        stream.on('data', (chunk) => {
            const partes = (resto + chunk.toString('utf8')).split('\n');
            resto = partes.pop();
            for (const linea of partes) {
                let ev; try { ev = JSON.parse(linea); } catch { continue; }
                const caida = esCaida(ev, paradasPropias);
                if (caida) {
                    console.warn(`[CAIDAS] ${caida.serverId} se detuvo solo (código ${caida.codigo}).`);
                    void logsServidor.foto(caida.serverId, 'caida', { codigo: caida.codigo });
                }
            }
        });
        const reintentar = () => { stream.removeAllListeners(); setTimeout(vigilarCaidas, 10000).unref(); };
        stream.on('end', reintentar);
        stream.on('error', reintentar);
    });
}

/** Deploys que quedaron a medias por un reinicio del demonio: si el contenedor existe y corre, quedan en marcha; si no, en error. */
async function reconciliarDeploysCortados() {
    if (registro.modo() !== 'mongo') return;
    const cortados = Object.values(registro.comoDB()).flatMap(d => d.servers).filter(s => s.status === 'deploying');
    if (!cortados.length) return;
    const estados = await estadosDocker();
    for (const s of cortados) {
        const corre = estados.get(`mc-${s.id}`)?.State === 'running';
        try {
            await registro.actualizar(s.id, corre ? { set: { status: 'running' } } : { set: { status: 'error', error: 'Deploy interrumpido por reinicio del demonio.', errorAt: new Date().toISOString() } });
        } catch (e) { console.warn(`[REGISTRO] No se pudo corregir ${s.id}: ${e.message}`); }
    }
}

// === LIMPIADOR DE SERVIDORES ATASCADOS (lib/limpiador.js; LIMPIADOR_ATASCADOS=false lo apaga) ===
function iniciarLimpiador() {
    const opciones = opcionesLimpiador(process.env);
    if (!opciones.activo) { console.log('[LIMPIADOR] Desactivado (LIMPIADOR_ATASCADOS=false).'); return; }
    const limpiador = crearLimpiador({
        registro, opciones,
        detener: async (srv) => {
            marcarParada(srv.id);
            for (const nombre of [srv.containerName || `mc-${srv.id}`, `playit-${srv.id}`]) {
                try { await docker.getContainer(nombre).stop(); } catch (e) { if (![304, 404].includes(e.statusCode)) throw e; }
            }
        },
        auditar: (evento, uid, serverId, datos) => void registrarAuditoria(evento, uid, serverId, datos),
    });
    let corriendo = false;
    setInterval(async () => {
        if (corriendo) return;
        corriendo = true;
        try { await limpiador.pasada(); } catch (e) { console.warn('[LIMPIADOR] ' + e.message); } finally { corriendo = false; }
    }, opciones.intervaloMs).unref();
}

// === INICIO DEL SERVIDOR ===
const PORT = process.env.PORT || 3000;
(async () => {
    await registro.iniciar(); // si Mongo no responde, arranca en modo lectura con projects.json (nunca bloquea el arranque)
    await reconciliarDeploysCortados();
    void logsServidor.iniciar();
    vigilarCaidas();
    iniciarLimpiador();
    // BIND_HOST: IP donde escucha el demonio (en la VPS, la de Tailscale: nunca la pública). Sin configurar, todas.
    server.listen(PORT, process.env.BIND_HOST || undefined, () => {
    console.log(`\n=================================================`);
    console.log(`🚀 DEMONIO PROSERVERS (Node.js) INICIADO`);
    console.log(`📡 Escuchando en el puerto: ${PORT}`);
    console.log(`🔒 Modo de seguridad híbrida: ACTIVADO`);
    console.log(`🐳 Docker socket: /var/run/docker.sock`);
    console.log(`🗄️  Registro de servidores: ${registro.modo() === 'mongo' ? 'MongoDB' : 'MODO LECTURA (projects.json)'}`);
    console.log(`=================================================\n`);
    });
})();