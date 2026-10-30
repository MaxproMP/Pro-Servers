require('dotenv').config(); // Lee proservers-bot/.env (en el host; nunca va dentro de la imagen)
const crypto = require('crypto');
const { Client, GatewayIntentBits, REST, Routes, MessageFlags, ActionRowBuilder, ButtonBuilder, ButtonStyle } = require('discord.js');
const express = require('express');
const sql = require('mssql');
const { crearConfirmaciones, mensajeError, llamarDaemon } = require('./lib/servidor');

// 1. CONFIGURACIÓN
const SERVIDOR_ID = process.env.DISCORD_GUILD_ID; // ID del servidor de Discord
const LARAVEL_URL = (process.env.LARAVEL_URL || 'http://laravel-api').replace(/\/$/, '');
const DAEMON_URL = (process.env.DAEMON_URL || 'http://backend:3000').replace(/\/$/, '');
if (!SERVIDOR_ID) {
    console.error('Falta DISCORD_GUILD_ID en proservers-bot/.env');
    process.exit(1);
}

const client = new Client({
    intents: [
        GatewayIntentBits.Guilds,
        GatewayIntentBits.GuildMembers,
    ],
});

const app = express();
app.use(express.json({ limit: '10kb' }));

// ⚠️ Los IDs reales de cada rol hay que cargarlos acá (Discord > Ajustes del servidor > Roles > Copiar ID).
const rolesPorPlan = {
    'ghost-warrior': 'ID_DEL_ROL_GHOST_WARRIOR',
    'netherite': 'ID_DEL_ROL_NETHERITE',
    'diamante': 'ID_DEL_ROL_DIAMANTE',
    'oro': 'ID_DEL_ROL_ORO',
    'cobre': 'ID_DEL_ROL_COBRE',
    'hierro': 'ID_DEL_ROL_HIERRO',
    'redstone': 'ID_DEL_ROL_REDSTONE'
};
const rolConfigurado = (id) => /^\d{17,20}$/.test(id || '');

const sqlConfig = {
    user: process.env.DB_USERNAME,
    password: process.env.DB_PASSWORD,
    database: process.env.DB_DATABASE,
    server: process.env.DB_HOST,
    pool: { max: 10, min: 0, idleTimeoutMillis: 30000 },
    // La base puede estar pausada: la primera conexión tarda hasta ~1 minuto en despertar.
    connectionTimeout: 90000,
    requestTimeout: 30000,
    options: { encrypt: true, trustServerCertificate: false }
};

// 2. BASE DE DATOS: una sola conexión (pool) al iniciar, compartida por todos los comandos
const pool = new sql.ConnectionPool(sqlConfig);
pool.on('error', (err) => console.error('Error del pool SQL:', err.message));
let poolListo = null;
function conectarBD() {
    if (!poolListo) {
        poolListo = pool.connect()
            .then(() => console.log('Base de datos conectada.'))
            .catch((err) => { poolListo = null; throw err; }); // si falla, el próximo comando reintenta
    }
    return poolListo;
}
conectarBD().catch((err) => console.error('No se pudo conectar a la base al iniciar:', err.message));

// 3. AUTENTICACIÓN ENTRE SERVICIOS (secreto compartido con el demonio)
function secretoValido(req) {
    const esperado = process.env.NODE_SECRET_KEY || '';
    const recibido = String(req.headers['x-daemon-secret'] || '');
    if (!esperado || recibido.length !== esperado.length) return false;
    return crypto.timingSafeEqual(Buffer.from(recibido), Buffer.from(esperado));
}

// 4. VINCULACIÓN: código de un solo uso enviado al correo registrado
const CODIGO_MINUTOS = 10;
const CODIGO_INTENTOS = 5;
const ESPERA_MS = 60 * 1000;
const pendientes = new Map(); // discordId -> { hash, clienteId, vence, intentos }
const ultimoPedido = new Map(); // discordId -> timestamp

const hashCodigo = (c) => crypto.createHash('sha256').update(String(c)).digest();
setInterval(() => {
    const ahora = Date.now();
    for (const [k, v] of pendientes) if (v.vence < ahora) pendientes.delete(k);
    for (const [k, t] of ultimoPedido) if (ahora - t > ESPERA_MS) ultimoPedido.delete(k);
}, 60 * 1000).unref();

async function enviarCodigoPorCorreo(email, codigo) {
    const r = await fetch(`${LARAVEL_URL}/api/internal/bot/codigo-vinculacion`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'x-daemon-secret': process.env.NODE_SECRET_KEY || '' },
        body: JSON.stringify({ email, codigo }),
        signal: AbortSignal.timeout(20000),
    });
    if (!r.ok) throw new Error(`Laravel respondió ${r.status}`);
}

// 5. CONTROL DEL SERVIDOR DE MINECRAFT (el demonio valida que el servidor sea del que escribe)
const OPCION_SERVIDOR = { name: 'servidor', type: 3, description: 'Cuál de tus servidores.', required: true, autocomplete: true };
const OPCION_NICK = { name: 'nick', type: 3, description: 'Nick del jugador en Minecraft.', required: true, min_length: 3, max_length: 16 };
const confirmaciones = crearConfirmaciones();
const VERBOS = { iniciar: 'Iniciar', detener: 'Detener', reiniciar: 'Reiniciar' };
const ejecutarAccion = (discordId, serverId, accion, nick) =>
    llamarDaemon(DAEMON_URL, process.env.NODE_SECRET_KEY, '/api/bot/servidor', { discordId, serverId, accion, ...(nick ? { nick } : {}) });
const textoResultado = ({ status, cuerpo }, ok) => (status === 200 ? `✅ ${ok}` : mensajeError(status));

// 6. REGISTRO DE SLASH COMMANDS AL INICIAR
client.once('clientReady', async () => {
    console.log(`¡Sistemas en línea! Operando bajo la designación: ${client.user.tag}`);

    const rest = new REST({ version: '10' }).setToken(process.env.DISCORD_TOKEN);
    const comandos = [
        { name: 'ping', description: 'Verifica el estado del bot y del servidor.' },
        {
            name: 'vincular',
            description: 'Vincula tu cuenta del panel web con tu perfil de Discord.',
            options: [{ name: 'email', type: 3, description: 'El correo electrónico que usaste para registrarte en el panel.', required: true }]
        },
        {
            name: 'verificar',
            description: 'Confirma la vinculación con el código que te enviamos por correo.',
            options: [{ name: 'codigo', type: 3, description: 'El código de 6 dígitos del correo.', required: true }]
        },
        {
            name: 'servidor',
            description: 'Controla tu servidor de Minecraft.',
            options: ['estado', 'iniciar', 'detener', 'reiniciar'].map((n) => ({
                name: n, type: 1, description: `${n[0].toUpperCase()}${n.slice(1)} tu servidor.`,
                options: [OPCION_SERVIDOR],
            })),
        },
        { name: 'op', description: 'Da administrador (op) a un jugador de tu servidor.', options: [OPCION_NICK, OPCION_SERVIDOR] },
        { name: 'deop', description: 'Quita el administrador (op) a un jugador de tu servidor.', options: [OPCION_NICK, OPCION_SERVIDOR] },
    ];

    try {
        console.log('Registrando Slash Commands (/)....');
        await rest.put(Routes.applicationGuildCommands(client.user.id, SERVIDOR_ID), { body: comandos });
        console.log('✅ Slash Commands instalados con éxito en el servidor.');
    } catch (error) {
        console.error('Error al registrar comandos:', error);
    }
});

// 7. RESPUESTA A LOS SLASH COMMANDS
client.on('interactionCreate', async interaction => {
    if (interaction.isAutocomplete()) return autocompletarServidor(interaction);
    if (interaction.isButton()) return manejarBoton(interaction);
    if (!interaction.isChatInputCommand()) return;
    const efimero = { flags: MessageFlags.Ephemeral };

    if (interaction.commandName === 'servidor') {
        const accion = interaction.options.getSubcommand();
        const serverId = interaction.options.getString('servidor');
        if (accion === 'estado') {
            await interaction.deferReply(efimero);
            const r = await ejecutarAccion(interaction.user.id, serverId, accion);
            const txt = { running: '🟢 En línea', stopped: '🔴 Detenido', frozen: '🧊 Congelado (Zona de Hielo)' }[r.cuerpo.estado];
            return interaction.editReply(r.status === 200 && txt ? `Tu servidor está: ${txt}` : mensajeError(r.status));
        }
        if (accion === 'iniciar') {
            await interaction.deferReply(efimero);
            return interaction.editReply(textoResultado(await ejecutarAccion(interaction.user.id, serverId, accion), 'Servidor iniciándose. En un momento estará en línea.'));
        }
        const token = confirmaciones.crear(interaction.user.id, { serverId, accion });
        const fila = new ActionRowBuilder().addComponents(
            new ButtonBuilder().setCustomId(`srv:ok:${token}`).setLabel(`Sí, ${accion}`).setStyle(ButtonStyle.Danger),
            new ButtonBuilder().setCustomId(`srv:no:${token}`).setLabel('Cancelar').setStyle(ButtonStyle.Secondary),
        );
        return interaction.reply({ content: `⚠️ ¿Seguro que querés **${accion}** tu servidor? Los jugadores conectados se van a desconectar. Tenés 60 segundos.`, components: [fila], ...efimero });
    }

    if (interaction.commandName === 'op' || interaction.commandName === 'deop') {
        await interaction.deferReply(efimero);
        const nick = interaction.options.getString('nick').trim();
        const r = await ejecutarAccion(interaction.user.id, interaction.options.getString('servidor'), interaction.commandName, nick);
        return interaction.editReply(textoResultado(r, interaction.commandName === 'op' ? `**${nick}** ahora es administrador (op).` : `**${nick}** ya no es administrador.`));
    }

    if (interaction.commandName === 'ping') {
        return interaction.reply({ content: '¡Pong! Servidor operando al 100%.', ...efimero });
    }

    if (interaction.commandName === 'vincular') {
        const email = interaction.options.getString('email').trim().toLowerCase();
        const discordId = interaction.user.id;

        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) || email.length > 255) {
            return interaction.reply({ content: '❌ Ese correo no parece válido. Revisá que esté bien escrito.', ...efimero });
        }
        if (Date.now() - (ultimoPedido.get(discordId) || 0) < ESPERA_MS) {
            return interaction.reply({ content: '⏳ Esperá un minuto antes de pedir otro código.', ...efimero });
        }
        ultimoPedido.set(discordId, Date.now());
        await interaction.reply({ content: 'Procesando tu solicitud…', ...efimero });

        try {
            await conectarBD();
            const r = await pool.request().input('email', sql.NVarChar(255), email)
                .query('SELECT TOP 1 id, discord_id FROM clientes WHERE email = @email AND deleted_at IS NULL');
            const cliente = r.recordset[0];

            // Si la cuenta existe y no está vinculada a otro Discord, se manda el código a su correo registrado.
            // La respuesta es la misma exista o no el correo: no se revela quién tiene cuenta.
            if (cliente && (!cliente.discord_id || cliente.discord_id === discordId)) {
                const codigo = String(crypto.randomInt(0, 1000000)).padStart(6, '0');
                await enviarCodigoPorCorreo(email, codigo);
                pendientes.set(discordId, { hash: hashCodigo(codigo), clienteId: cliente.id, vence: Date.now() + CODIGO_MINUTOS * 60 * 1000, intentos: 0 });
            }
            await interaction.editReply(`📧 Si ese correo está registrado, te enviamos un código de 6 dígitos. Escribí **/verificar** con el código antes de ${CODIGO_MINUTOS} minutos.`);
        } catch (err) {
            console.error('Error en /vincular:', err.message);
            await interaction.editReply('⚠️ No pudimos procesar la vinculación ahora. Probá de nuevo en unos minutos.');
        }
    }

    if (interaction.commandName === 'verificar') {
        const discordId = interaction.user.id;
        const codigo = interaction.options.getString('codigo').trim();
        const p = pendientes.get(discordId);

        if (!p || p.vence < Date.now()) {
            pendientes.delete(discordId);
            return interaction.reply({ content: '❌ No hay un código vigente. Pedí uno nuevo con **/vincular**.', ...efimero });
        }
        if (++p.intentos > CODIGO_INTENTOS) {
            pendientes.delete(discordId);
            return interaction.reply({ content: '❌ Demasiados intentos. Pedí un código nuevo con **/vincular**.', ...efimero });
        }
        if (!crypto.timingSafeEqual(hashCodigo(codigo), p.hash)) {
            return interaction.reply({ content: '❌ El código no coincide. Revisalo e intentá de nuevo.', ...efimero });
        }

        await interaction.reply({ content: 'Confirmando…', ...efimero });
        try {
            await conectarBD();
            await pool.request().input('discord', sql.NVarChar(64), discordId).input('id', sql.BigInt, p.clienteId)
                .query('UPDATE clientes SET discord_id = @discord WHERE id = @id');
            pendientes.delete(discordId); // un solo uso
            await interaction.editReply('✅ **¡Cuenta vinculada con éxito!** Ya estás integrado al sistema de ProServers.');
        } catch (err) {
            console.error('Error en /verificar:', err.message);
            await interaction.editReply('⚠️ No pudimos guardar la vinculación. Probá de nuevo en unos minutos.');
        }
    }
});

// Botones de confirmación: solo quien pidió la acción, una vez y dentro de los 60 segundos
async function manejarBoton(interaction) {
    const [pref, decision, token] = interaction.customId.split(':');
    if (pref !== 'srv' || !['ok', 'no'].includes(decision) || !token) return;
    const quita = { components: [] };
    if (decision === 'no') {
        confirmaciones.cancelar(token, interaction.user.id);
        return interaction.update({ content: 'Cancelado. No se hizo ningún cambio.', ...quita });
    }
    const c = confirmaciones.consumir(token, interaction.user.id);
    if (!c.ok) {
        const texto = { ajena: '❌ Esta confirmación no es tuya.', expirada: '⌛ La confirmación expiró. Volvé a ejecutar el comando.' }[c.motivo] || '⌛ Esta confirmación ya no está disponible.';
        return c.motivo === 'ajena' ? interaction.reply({ content: texto, flags: MessageFlags.Ephemeral }) : interaction.update({ content: texto, ...quita });
    }
    await interaction.update({ content: `⏳ ${VERBOS[c.datos.accion]}…`, ...quita });
    const r = await ejecutarAccion(interaction.user.id, c.datos.serverId, c.datos.accion);
    return interaction.editReply(textoResultado(r, c.datos.accion === 'detener' ? 'Servidor detenido.' : 'Servidor reiniciándose. En un momento estará en línea.'));
}

// Autocompletado: solo los servidores del que escribe (el demonio los filtra por su cuenta vinculada)
async function autocompletarServidor(interaction) {
    try {
        const enfocado = interaction.options.getFocused().toLowerCase();
        const { status, cuerpo } = await llamarDaemon(DAEMON_URL, process.env.NODE_SECRET_KEY, '/api/bot/servidores', { discordId: interaction.user.id });
        const lista = status === 200 ? cuerpo.servidores || [] : [];
        await interaction.respond(lista
            .filter((s) => `${s.name} ${s.id}`.toLowerCase().includes(enfocado))
            .slice(0, 25)
            .map((s) => ({ name: `${s.name} (${s.edition === 'bedrock' ? 'Bedrock' : 'Java'})`.slice(0, 100), value: s.id })));
    } catch {
        // el autocompletado vence a los 3 s: si no alcanzamos a responder, Discord simplemente no muestra opciones
    }
}

// 8. AUTO-ASIGNACIÓN DE ROLES (la llama el demonio con el secreto compartido)
app.post('/api/bot/asignar-rol', async (req, res) => {
    if (!secretoValido(req)) return res.status(403).json({ error: 'Acceso denegado' });

    const { discordId, planNombre } = req.body;
    if (!discordId || !planNombre) return res.status(400).json({ error: 'Faltan datos' });

    const rolId = rolesPorPlan[String(planNombre).toLowerCase()];
    if (!rolConfigurado(rolId)) return res.status(404).json({ error: 'Rol no configurado para ese plan' });

    let member;
    try {
        const guild = await client.guilds.fetch(SERVIDOR_ID);
        member = await guild.members.fetch(discordId);
        await member.roles.add(rolId);
    } catch (error) {
        console.error('Error al asignar rol:', error.message);
        return res.status(500).json({ error: 'Fallo interno en Discord' });
    }

    // El aviso por mensaje directo es opcional: con los DM cerrados el rol ya quedó asignado.
    try {
        await member.send(`¡Tu pago fue procesado con éxito! Se te ha asignado el rango **${String(planNombre).toUpperCase()}** en Discord.`);
    } catch (error) {
        console.warn('No se pudo enviar el DM (probablemente tiene los mensajes directos cerrados).');
    }
    return res.json({ status: 'Rol asignado' });
});

// 9. DIFUSIÓN GLOBAL (la llama el demonio Node con el secreto compartido)
app.post('/api/bot/broadcast', async (req, res) => {
    if (!secretoValido(req)) return res.status(403).json({ error: 'Acceso denegado' });

    const { message, level, author } = req.body;
    const canalId = process.env.DISCORD_ANNOUNCE_CHANNEL_ID;
    if (!message) return res.status(400).json({ error: 'Falta el mensaje' });
    if (!canalId) return res.status(503).json({ error: 'DISCORD_ANNOUNCE_CHANNEL_ID no está configurado' });

    try {
        const canal = await client.channels.fetch(canalId);
        const icono = { danger: '🚨', warn: '⚠️', info: '📢' }[level] || '📢';
        await canal.send(`${icono} **${author || 'ProServers'}**: ${String(message).slice(0, 1800)}`);
        res.json({ status: 'enviado' });
    } catch (error) {
        res.status(500).json({ error: 'Fallo al enviar a Discord' });
    }
});

app.listen(3001, () => {
    console.log('Receptor de Webhooks del bot escuchando en el puerto 3001');
});

client.login(process.env.DISCORD_TOKEN);
