'use strict';
/** Antepone un emoji al nombre de cada canal creado por reconstruir.js (no toca categorías ni los canales protegidos). */
const path = require('path');
const { crearAuditoria } = require('../lib/auditoria');

const EMOJI = {
    INFO: { bienvenida: '👋', reglas: '📕', 'verificación': '✅', anuncios: '📢', actualizaciones: '🔄', estado: '📡' },
    COMUNIDAD: { general: '💬', 'chat-es': '💭', enlaces: '🔗', sorteos: '🎁', invitaciones: '💌', 'rw-invites': '🏆', autoroles: '🎭' },
    SERVICIOS: { pagos: '💳', 'minecraft-hosting': '🧱', vps: '💻', dominios: '🌐', 'network-hosting': '🚀', teamspeak: '🎧', 'servidores-clientes': '📦', comandos: '🤖' },
    SOPORTE: { tickets: '🎫', 'chat-cliente': '🙋', 'anuncios-clientes': '📣', beneficios: '💎' },
    ALIANZAS: { 'normas-alianzas': '📜', alianzas: '🤝', 'afiliación': '🔖', 'mini-alianza': '✨' },
    STAFF: { 'staff-chat': '🔒', 'staff-comandos': '🔧', 'moderación': '🔨', 'plantilla-alianzas': '📝', 'Staff VC': '🎤' },
    'AUDITORÍA': { 'logs-roles': '🏅', 'logs-servidor': '📚', 'logs-mensajes': '📨', 'logs-tickets': '🧾', 'logs-canales': '🧭', 'logs-baneados': '🚫' },
};

(async () => {
    process.loadEnvFile(path.join(__dirname, '..', '.env'));
    const H = { Authorization: `Bot ${process.env.DISCORD_TOKEN}`, 'Content-Type': 'application/json' };
    const G = process.env.DISCORD_GUILD_ID;
    const prot = new Set(String(process.env.PROTEGIDOS_IDS || '').split(',').map((s) => s.trim()));
    const ch = await (await fetch(`https://discord.com/api/v10/guilds/${G}/channels`, { headers: H })).json();
    const cats = new Map(ch.filter((c) => c.type === 4).map((c) => [c.id, c.name]));
    const res = [];
    for (const c of ch.filter((x) => x.type !== 4 && !prot.has(x.id))) {
        const emoji = EMOJI[cats.get(c.parent_id)]?.[c.name];
        if (!emoji) { console.log(`  · sin cambio: ${c.name}`); continue; }
        const nuevo = `${emoji}${c.name}`;
        for (let i = 0; i < 4; i++) {
            const r = await fetch(`https://discord.com/api/v10/channels/${c.id}`, { method: 'PATCH', headers: H, body: JSON.stringify({ name: nuevo }) });
            if (r.status === 429) { const espera = ((await r.json()).retry_after || 2) * 1000 + 300; await new Promise((ok) => setTimeout(ok, espera)); continue; }
            const ok = r.ok; res.push({ tipo: 'renombrar_canal', nombre: nuevo, ok, ...(ok ? {} : { error: `HTTP ${r.status}` }) });
            console.log(`  ${ok ? '✓' : '✗ HTTP ' + r.status} ${cats.get(c.parent_id)}: ${c.name} -> ${nuevo}`);
            break;
        }
        await new Promise((ok) => setTimeout(ok, 400));
    }
    crearAuditoria().registrar({ evento: 'emojis_canales', ok: res.filter((r) => r.ok).length, fallas: res.filter((r) => !r.ok).length, acciones: res });
    console.log(`\n${res.filter((r) => r.ok).length}/${res.length} canales renombrados`);
})().catch((e) => { console.error('Error:', e.message); process.exit(1); });
