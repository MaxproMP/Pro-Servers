'use strict';
// Servicios a los que llama el demonio: Laravel (auditoría, permisos de invitados, dueño para el bot) y el bot de Discord
// (anuncios). En la VM se llega por la red de contenedores (laravel-api, discord-bot); en la VPS, por el puente interno
// (gateway-interno), que publica solo en la IP de Tailscale de la VM. Las llamadas siempre llevan x-daemon-secret.
//
// Entorno: LARAVEL_URL (por defecto http://laravel-api) y DISCORD_BOT_URL (por defecto http://discord-bot:3001).

const POR_DEFECTO = {
    laravel: 'http://laravel-api',
    bot: 'http://discord-bot:3001',
};

/** URL base de un servicio: vacía = la de siempre; si no es http(s) válida, error al arrancar (nunca se adivina). */
function urlServicio(valor, porDefecto, nombre = 'URL') {
    const v = String(valor ?? '').trim();
    if (!v) return porDefecto;
    let u;
    try { u = new URL(v); } catch { throw new Error(`${nombre} no es una URL válida.`); }
    if (u.protocol !== 'http:' && u.protocol !== 'https:') throw new Error(`${nombre} tiene que ser http o https.`);
    if (u.username || u.password || u.search || u.hash) throw new Error(`${nombre} no puede llevar usuario, consulta ni fragmento.`);
    return v.replace(/\/+$/, '');
}

function serviciosDesdeEntorno(env = process.env) {
    return {
        laravel: urlServicio(env.LARAVEL_URL, POR_DEFECTO.laravel, 'LARAVEL_URL'),
        bot: urlServicio(env.DISCORD_BOT_URL, POR_DEFECTO.bot, 'DISCORD_BOT_URL'),
    };
}

module.exports = { urlServicio, serviciosDesdeEntorno, POR_DEFECTO };
