require('dotenv').config(); // Lee proservers-architect/.env (en el host; nunca va dentro de la imagen)
const Groq = require('groq-sdk');
const {
    Client, GatewayIntentBits, REST, Routes, SlashCommandBuilder, PermissionFlagsBits, MessageFlags,
    ActionRowBuilder, ButtonBuilder, ButtonStyle,
} = require('discord.js');
const { leerConfig } = require('./lib/config');
const { pedirPlan } = require('./lib/groq');
const { construirCambios, resumir, tomarSnapshot, ejecutar } = require('./lib/aplicar');
const { crearAuditoria } = require('./lib/auditoria');
const { crearPlanes } = require('./lib/planes');
const { describirPlan } = require('./lib/mostrar');

const cfg = leerConfig();
if (cfg.falta.length) {
    console.error(`Faltan variables en proservers-architect/.env: ${cfg.falta.join(', ')}`);
    process.exit(1);
}

const groq = new Groq({ apiKey: cfg.groqKey });
const planes = crearPlanes();
const auditoria = crearAuditoria();
const client = new Client({ intents: [GatewayIntentBits.Guilds] });

const comando = new SlashCommandBuilder()
    .setName('arquitecto')
    .setDescription('Remodela la estructura del servidor con un plan generado por IA')
    .setDefaultMemberPermissions(PermissionFlagsBits.Administrator)
    .addSubcommand((s) => s.setName('plan').setDescription('Genera un plan de roles y canales (no cambia nada)')
        .addStringOption((o) => o.setName('descripcion').setDescription('Qué estructura querés').setRequired(true).setMaxLength(600)))
    .addSubcommand((s) => s.setName('aplicar').setDescription('Aplica un plan generado (pide confirmación)')
        .addStringOption((o) => o.setName('plan_id').setDescription('ID del plan').setRequired(true).setMaxLength(16)));

const esAdmin = (interaction) => !!interaction.member?.roles?.cache?.some((r) => cfg.admins.has(r.id));
const responder = (interaction, content, extra = {}) => interaction.editReply({ content, ...extra }).catch(() => {});

async function cmdPlan(interaction) {
    await interaction.deferReply({ flags: MessageFlags.Ephemeral });
    const r = await pedirPlan(interaction.options.getString('descripcion', true), { cliente: groq, modelo: cfg.groqModelo, protegidos: cfg.protegidos });
    if (!r.ok) return responder(interaction, `❌ ${r.errores.join('\n').slice(0, 1800)}`);
    const id = planes.guardar(interaction.user.id, r.plan);
    return responder(interaction, `${describirPlan(r.plan)}\n\n**plan_id:** \`${id}\` (vale 30 min). Para aplicarlo: \`/arquitecto aplicar plan_id:${id}\`${cfg.dryRun ? '\n⚠️ DRY_RUN activo: aplicar solo mostrará lo que haría.' : ''}`);
}

async function cmdAplicar(interaction) {
    await interaction.deferReply({ flags: MessageFlags.Ephemeral });
    const id = interaction.options.getString('plan_id', true).trim();
    const p = planes.obtener(id, interaction.user.id);
    if (!p.ok) return responder(interaction, p.motivo === 'ajeno' ? '❌ Ese plan lo generó otra persona.' : '❌ Plan inexistente o vencido. Generá uno nuevo con /arquitecto plan.');

    const cambios = construirCambios(p.plan, await tomarSnapshot(interaction.guild), cfg.protegidos);
    if (!cambios.acciones.length) return responder(interaction, `No hay nada para cambiar.\n${resumir(cambios)}`);

    if (cfg.dryRun) {
        auditoria.registrar({ evento: 'aplicar_dry_run', usuario: interaction.user.id, plan: id, acciones: cambios.acciones.length });
        return responder(interaction, `🧪 **DRY_RUN** (no se cambia nada). Esto haría:\n${resumir(cambios)}`);
    }
    const botones = new ActionRowBuilder().addComponents(
        new ButtonBuilder().setCustomId(`arq:ok:${id}`).setLabel('Confirmar y aplicar').setStyle(ButtonStyle.Danger),
        new ButtonBuilder().setCustomId(`arq:no:${id}`).setLabel('Cancelar').setStyle(ButtonStyle.Secondary),
    );
    return responder(interaction, `⚠️ **Vas a modificar el servidor.**\n${resumir(cambios, 1700)}`, { components: [botones] });
}

async function manejarBoton(interaction) {
    const [, accion, id] = interaction.customId.split(':');
    if (accion === 'no') return interaction.update({ content: 'Cancelado. No se cambió nada.', components: [] }).catch(() => {});
    if (!esAdmin(interaction)) return interaction.reply({ content: '❌ No tenés permiso.', flags: MessageFlags.Ephemeral });
    const p = planes.obtener(id, interaction.user.id);
    if (!p.ok) return interaction.update({ content: '❌ Plan inexistente, vencido o de otra persona.', components: [] }).catch(() => {});
    planes.quitar(id); // un solo uso
    await interaction.update({ content: '⏳ Aplicando…', components: [] }).catch(() => {});

    if (cfg.dryRun) return responder(interaction, '🧪 DRY_RUN activo: no se aplicó nada.');
    const cambios = construirCambios(p.plan, await tomarSnapshot(interaction.guild), cfg.protegidos); // estado fresco, por si cambió algo
    const res = await ejecutar(interaction.guild, cambios.acciones);
    const fallas = res.filter((r) => !r.ok);
    auditoria.registrar({
        evento: 'aplicar', usuario: interaction.user.id, plan: id, dryRun: false,
        acciones: res.map((r) => ({ tipo: r.accion.tipo, nombre: r.accion.nombre, ok: r.ok, ...(r.error ? { error: r.error } : {}) })),
    });
    return responder(interaction, `✅ Listo: ${res.length - fallas.length}/${res.length} cambios aplicados.${fallas.length ? `\n❌ Fallaron:\n${fallas.map((f) => `• ${f.accion.tipo} ${f.accion.nombre}: ${f.error}`).join('\n').slice(0, 1200)}` : ''}`);
}

client.on('interactionCreate', async (interaction) => {
    try {
        if (interaction.guildId !== cfg.guildId) return; // solo el servidor configurado; cualquier otro se ignora
        if (interaction.isButton() && interaction.customId.startsWith('arq:')) return await manejarBoton(interaction);
        if (!interaction.isChatInputCommand() || interaction.commandName !== 'arquitecto') return;
        if (!esAdmin(interaction)) return await interaction.reply({ content: '❌ Solo los administradores pueden usar este comando.', flags: MessageFlags.Ephemeral });
        return await (interaction.options.getSubcommand() === 'plan' ? cmdPlan(interaction) : cmdAplicar(interaction));
    } catch (e) {
        console.error('Error en interacción:', e?.message || e);
        const msg = '❌ Ocurrió un error. No se aplicó nada que no figure en la auditoría.';
        if (interaction.deferred || interaction.replied) interaction.editReply({ content: msg, components: [] }).catch(() => {});
        else interaction.reply({ content: msg, flags: MessageFlags.Ephemeral }).catch(() => {});
    }
});

client.once('clientReady', async () => {
    console.log(`Arquitecto en línea como ${client.user.tag} (DRY_RUN=${cfg.dryRun})`);
    try {
        await new REST({ version: '10' }).setToken(cfg.token).put(Routes.applicationGuildCommands(cfg.clientId, cfg.guildId), { body: [comando.toJSON()] });
    } catch (e) { console.error('No se pudieron registrar los comandos:', e?.message || e); }
});

process.on('unhandledRejection', (e) => console.error('Rechazo no manejado:', e?.message || e));
client.login(cfg.token);
