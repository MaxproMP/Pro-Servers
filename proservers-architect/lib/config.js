'use strict';

const lista = (v) => String(v || '').split(',').map((s) => s.trim()).filter(Boolean);

/** Lee la configuración del entorno. DRY_RUN es true salvo que valga exactamente "false". */
function leerConfig(env = process.env) {
    const falta = ['DISCORD_TOKEN', 'DISCORD_CLIENT_ID', 'DISCORD_GUILD_ID', 'GROQ_API_KEY', 'ADMIN_ROLE_IDS'].filter((k) => !String(env[k] || '').trim());
    return {
        falta,
        token: env.DISCORD_TOKEN,
        clientId: env.DISCORD_CLIENT_ID,
        guildId: env.DISCORD_GUILD_ID,
        groqKey: env.GROQ_API_KEY,
        groqModelo: String(env.GROQ_MODEL || '').trim() || 'llama-3.3-70b-versatile',
        admins: new Set(lista(env.ADMIN_ROLE_IDS)),
        protegidos: new Set(lista(env.PROTEGIDOS_IDS)),
        dryRun: String(env.DRY_RUN ?? 'true').trim().toLowerCase() !== 'false',
    };
}

module.exports = { leerConfig, lista };
